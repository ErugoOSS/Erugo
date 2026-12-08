#!/usr/bin/env python3
"""Exercise the *unchanged* external contracts against an isolated Erugo deployment.

Read-only health checks by default. Write tests require --create-test-shares.
Optional email tests create actual invitations and may send email. No automatic
cleanup: delete the printed test shares/invitations in the staging admin UI.
"""
import argparse
import getpass
import json
import os
import re
import sys
import uuid
from urllib.error import HTTPError, URLError
from urllib.parse import quote, urlsplit
from urllib.request import HTTPRedirectHandler, Request, build_opener


class NoRedirect(HTTPRedirectHandler):
    # Never follow a redirect with an integration credential attached.
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


OPENER = build_opener(NoRedirect())
MAX_BODY = 2 * 1024 * 1024


class VerificationError(Exception):
    pass


def require(condition, message):
    if not condition:
        raise VerificationError(message)


def checked_base(value):
    parts = urlsplit(value)
    if parts.scheme not in ('http', 'https') or not parts.hostname or parts.username or parts.password or parts.query or parts.fragment or parts.path not in ('', '/'):
        raise argparse.ArgumentTypeError('Use the Erugo origin, e.g. https://erugo.example.com (no path or credentials).')
    return value.rstrip('/')


def request(url, method='GET', headers=None, body=None, timeout=120):
    req = Request(url, data=body, headers={'Accept': 'application/json', 'Accept-Encoding': 'identity', **(headers or {})}, method=method)
    try:
        response = OPENER.open(req, timeout=timeout)
    except HTTPError as exc:
        response = exc
    except (URLError, TimeoutError, OSError) as exc:
        # Do not print arbitrary error bodies, token headers, or URLs containing share IDs.
        raise VerificationError(f'HTTP connection failed ({type(exc).__name__}).') from None
    with response:
        data = response.read(MAX_BODY + 1)
        require(len(data) <= MAX_BODY, 'Unexpectedly large response.')
        return response.status, response.headers, data


def decode(result, expected_status, description):
    status, _, body = result
    require(status == expected_status, f'{description}: expected HTTP {expected_status}, received {status}.')
    try:
        parsed = json.loads(body)
    except (ValueError, UnicodeError):
        raise VerificationError(f'{description}: response is not JSON.') from None
    require(isinstance(parsed, dict), f'{description}: expected JSON object.')
    return parsed


def multipart(fields, filename, data, field='file'):
    boundary = 'erugo-smoke-' + uuid.uuid4().hex
    chunks = []
    for key, value in fields.items():
        chunks.extend([f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"\r\n\r\n'.encode(), str(value).encode(), b'\r\n'])
    chunks.extend([f'--{boundary}\r\nContent-Disposition: form-data; name="{field}"; filename="{filename}"\r\nContent-Type: text/plain\r\n\r\n'.encode(), data, b'\r\n', f'--{boundary}--\r\n'.encode()])
    return {'Content-Type': f'multipart/form-data; boundary={boundary}'}, b''.join(chunks)


def create_share(base, token, auth_header, rate, email=None):
    marker = uuid.uuid4().hex[:12]
    content = (f'Erugo backwards compatibility test {marker}\n' * 8).encode()
    name = f'Integration smoke test {marker}'
    fields = {'name': name, 'description': 'Disposable compatibility check', 'download_speed_limit_kbps': rate}
    if email:
        fields.update({'recipient_email': email, 'recipient_name': 'Integration test'})
    headers, body = multipart(fields, f'smoke-{marker}.txt', content)
    headers[auth_header] = token if auth_header == 'X-Erugo-Api-Token' else 'Bearer ' + token
    result = decode(request(base + '/api/integrations/convertx/share', 'POST', headers, body), 200, 'ConvertX create share')
    require(result.get('status') == 'success' and result.get('message') == 'Share created', 'ConvertX legacy status/message changed.')
    require(result.get('email_sent') is bool(email), 'Unexpected ConvertX email_sent value (queued, not delivered).')
    share = result.get('data', {}).get('share', {})
    long_id = share.get('long_id')
    require(isinstance(share.get('id'), int) and not isinstance(share['id'], bool), 'Missing numeric share ID.')
    require(isinstance(long_id, str) and re.fullmatch(r'[A-Za-z0-9_-]+', long_id), 'Missing or invalid long_id.')
    require(share.get('download_speed_limit_kbps') == rate, 'Download speed value changed.')
    link = result.get('share_url')
    require(isinstance(link, str) and share.get('url') == link, 'Legacy share URL fields are missing or differ.')
    # Compare against the actual URL used by the existing client, not a constructed production hostname.
    require(link == base + '/shares/' + long_id, 'Share URL differs from the requested origin; check trusted proxy/base URL configuration.')
    print(f'PASS: ConvertX {auth_header} (test share {share["id"]}, name: {name})', flush=True)
    path = '/api/shares/' + quote(long_id, safe='') + '/download'
    status, response_headers, downloaded = request(base + path, headers={'Accept': '*/*'})
    require(status == 200 and downloaded == content, 'Legacy download route failed to return exact uploaded bytes.')
    if rate:
        require(response_headers.get('X-Erugo-Bandwidth-Limit') == str(rate * 125), 'Download bandwidth header changed.')
    status, response_headers, partial = request(base + path, headers={'Range': 'bytes=3-9', 'Accept': '*/*'})
    require(status == 206 and partial == content[3:10] and response_headers.get('Content-Range') == f'bytes 3-9/{len(content)}', 'Range download mismatch.')
    status, response_headers, body = request(base + path, 'HEAD', {'Accept': '*/*'})
    require(status == 200 and not body and response_headers.get('Content-Length') == str(len(content)), 'HEAD download metadata mismatch.')
    # Native API must see shares created by the old API, using its own public download route.
    native = '/api/app/v1/shares/' + quote(long_id, safe='') + '/download'
    status, _, data = request(base + native, headers={'Accept': '*/*'})
    require(status == 200 and data == content, 'Native download cannot read a ConvertX-created share.')
    print('PASS: full download, Range, HEAD and native download', flush=True)


def verify(base, token=None, writes=False, recipient=None, reverse_recipient=None, scanner=None):
    health = decode(request(base + '/api/health'), 200, 'Legacy health')
    require(health.get('status') == 'success', 'Legacy health response failed.')
    print('PASS: existing Erugo health API', flush=True)
    native_config = decode(request(base + '/api/app/v1/config'), 200, 'Native config')
    require(native_config.get('status') == 'success' and isinstance(native_config.get('data', {}).get('instance'), dict), 'Native configuration response failed.')
    print('PASS: maintainer native configuration API', flush=True)
    if scanner:
        headers, body = multipart({}, 'clean-smoke.txt', b'Erugo clean scanner verification\n', 'FILES')
        result = decode(request(scanner, 'POST', headers, body), 200, 'ClamAV scan')
        results = result.get('data', {}).get('result', [])
        require(result.get('success', True) is True and isinstance(results, list) and bool(results) and all(isinstance(row, dict) and row.get('is_infected') in (False, 0, '0') for row in results), 'ClamAV did not return an explicit clean result.')
        print('PASS: ClamAV REST multipart FILES contract (clean fixture)', flush=True)
    if not writes:
        return
    require(bool(token), 'Missing integration token.')
    for endpoint in ('/api/integrations/convertx/share', '/api/integrations/filebrowser/reverse-share'):
        result = decode(request(base + endpoint, 'POST', {'Content-Type': 'application/json'}, b'{}'), 401, 'Legacy missing-token check')
        require(result.get('status') == 'error' and result.get('message') == 'Unauthorized (invalid API token)', 'Legacy missing-token response changed.')
        decode(request(base + endpoint, 'POST', {'Content-Type': 'application/json', 'X-Erugo-Api-Token': 'invalid-' + uuid.uuid4().hex}, b'{}'), 401, 'Legacy wrong-token check')
    print('PASS: both legacy routes reject missing/invalid tokens', flush=True)
    # An integration secret must never work as a user JWT on a protected route.
    decode(request(base + '/api/app/v1/users/me', headers={'Authorization': 'Bearer ' + token}), 401, 'Native JWT isolation')
    print('PASS: integration token cannot authenticate as a native user', flush=True)
    create_share(base, token, 'X-Erugo-Api-Token', 5000, recipient)
    create_share(base, token, 'Authorization', 0)
    if reverse_recipient:
        body = json.dumps({'recipient_name': 'Integration test', 'recipient_email': reverse_recipient, 'message': 'Disposable staging reverse-share invitation', 'upload_speed_limit_kbps': 10000}).encode()
        result = decode(request(base + '/api/integrations/filebrowser/reverse-share', 'POST', {'Content-Type': 'application/json', 'X-Erugo-Api-Token': token}, body), 200, 'File Browser reverse share')
        invite = result.get('data', {}).get('invite', {})
        require(result.get('status') == 'success' and result.get('message') == 'Reverse share invitation created' and isinstance(invite.get('id'), int) and invite.get('recipient_email') == reverse_recipient.strip().lower() and invite.get('recipient_name') == 'Integration test' and invite.get('upload_speed_limit_kbps') == 10000 and bool(invite.get('expires_at')), 'Reverse-share invitation response changed.')
        print(f'PASS: File Browser invitation contract (test invite {invite["id"]}); confirm delivery and upload manually.', flush=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--base-url', required=True, type=checked_base)
    parser.add_argument('--create-test-shares', action='store_true', help='Opt in to creating two disposable shares on staging.')
    parser.add_argument('--recipient', help='Optional controlled mailbox for the first share notification.')
    parser.add_argument('--reverse-recipient', help='Optional controlled mailbox for a real reverse-share invite.')
    parser.add_argument('--clamav-url', help='Optional scanner endpoint for a separate, clean FILES test.')
    args = parser.parse_args()
    if (args.recipient or args.reverse_recipient) and not args.create_test_shares:
        parser.error('Email/invitation checks require --create-test-shares.')
    token = None
    if args.create_test_shares:
        token = os.environ.get('CONVERTX_INTEGRATION_TOKEN') or getpass.getpass('Existing integration token: ')
        print('WRITE TEST: creates disposable shares; remove them in the staging UI afterwards.', flush=True)
    try:
        verify(args.base_url, token, args.create_test_shares, args.recipient, args.reverse_recipient, args.clamav_url)
    except (VerificationError, TypeError, KeyError, AttributeError) as exc:
        print(f'FAIL: {exc if isinstance(exc, VerificationError) else "Unexpected API response structure."}', file=sys.stderr)
        return 1
    print('Selected HTTP contract checks passed. This is not a full integration, AV-policy, SMTP-delivery, bandwidth or database-migration test.')
    return 0


if __name__ == '__main__':
    sys.exit(main())
