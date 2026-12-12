# Erugo API Tokens and the v1 API

A small API for scripts and tools: upload files, get a share link back, and look after your shares. You sign in with a personal API token instead of your password.

**Base URL:** `/api/v1`

**Required Headers:**
```
Authorization: Bearer <api_token>
Accept: application/json
```

---

## API tokens

Make a token under **Settings → My Account → API tokens**. Give it a name, tick what it may do, and pick when it expires. The token is shown once, when you make it. Erugo only stores a hash of it, so if you lose it, revoke it and make a new one.

A token looks like `erugo_Wq3…` and goes in the `Authorization` header.

### What a token can and can't do

- It works on `/api/v1` and on the resumable upload endpoint (`/files/`). Nowhere else. It can't change your password, your two-factor settings or your profile, it can't read or change server settings, and it can't make or revoke tokens.
- It only reaches your own shares. A token made by an admin has no admin rights.
- It stops working when your account is deactivated, when the admin requires two-factor authentication and you haven't set it up, and when the admin turns API tokens off.
- Resetting a forgotten password deletes all of your tokens, and so does an admin forcing a password reset. Make new ones afterwards.
- Changing your password in your profile does **not** revoke your tokens. Revoke them one by one in your profile. An admin can revoke all of a user's tokens from the Users screen.
- You can have up to 25 tokens. Guests can't have any.
- Creating a token asks for your current password. If you only ever sign in through an external provider and have no password, it doesn't.

### Scopes

| Scope | Lets the token |
|-------|----------------|
| `shares:read` | List your shares and see their files and download counts |
| `shares:create` | Upload files and create shares |
| `shares:manage` | Expire, extend, set a download limit on and delete your shares |
| `reverse-shares:create` | Send a reverse share invite |

`GET /me` needs no scope.

### Turning tokens off

An admin can turn API tokens off for the whole server under **Settings → System settings → Auth → Let people use API tokens** (the `api_tokens_enabled` setting, on by default). While it is off every token is refused and nobody can make a new one. Tokens are not deleted, so they work again if it is turned back on.

### Limits

- 120 requests a minute for each token.
- 20 requests a minute with a missing, wrong or expired token from one IP address.

Past either limit the answer is `429` with a `Retry-After` header.

---

## Common Response Formats

### Success Response

```json
{
    "status": "success",
    "message": "Share found",
    "data": { ... }
}
```

### Error Response

```json
{
    "status": "error",
    "code": "MISSING_SCOPE",
    "message": "This token does not have the shares:create scope",
    "data": { "required_scope": "shares:create" }
}
```

`code` and `data` are only there for some errors.

| Status | Code | When |
|--------|------|------|
| 401 | `INVALID_TOKEN` | No token, a wrong, expired or revoked token, or a browser session token |
| 403 | `API_TOKENS_DISABLED` | The admin has turned API tokens off |
| 403 | `ACCOUNT_INACTIVE` | Your account is deactivated or not verified yet |
| 403 | `PASSWORD_CHANGE_REQUIRED` | An admin forced a password reset. Sign in and set a new password |
| 403 | `TWO_FACTOR_SETUP_REQUIRED` | Two-factor authentication is required and you haven't set it up |
| 403 | `API_TOKENS_NOT_AVAILABLE` | Guest accounts can't use tokens |
| 403 | `MISSING_SCOPE` | The token doesn't have the scope this endpoint needs |
| 404 | | The share doesn't exist or isn't yours |
| 413 | | The files are larger than the maximum share size, or the request is larger than the server accepts |
| 422 | | Validation failed. `data.errors` lists the fields |
| 429 | `TOO_MANY_REQUESTS` | Too many requests. See `Retry-After` |

### Validation Error Response (HTTP 422)

```json
{
    "status": "error",
    "message": "Validation failed",
    "data": {
        "errors": {
            "expires_in": ["expires_in must be a number and a unit, such as 30m, 12h, 7d or 2w."]
        }
    }
}
```

### The share object

```json
{
    "id": 42,
    "long_id": "quiet-river-fox-lamp",
    "name": "Nightly build",
    "description": null,
    "url": "https://files.example.com/shares/quiet-river-fox-lamp",
    "download_url": "https://files.example.com/api/shares/quiet-river-fox-lamp/download",
    "status": "ready",
    "expires_at": "2026-12-15T10:00:00.000000Z",
    "expired": false,
    "password_protected": false,
    "download_limit": null,
    "download_count": 0,
    "size": 1048576,
    "file_count": 1,
    "received": false,
    "created_at": "2026-12-08T10:00:00.000000Z",
    "files": [
        { "id": 7, "name": "build.zip", "path": null, "size": 1048576, "type": "application/zip" }
    ]
}
```

- `url` is the share page, the link to give to people.
- `download_url` sends the file itself, or a zip when the share has several files. For a password-protected share it needs the password, so hand out `url` for those.
- `status` is `ready`, `pending_deletion` or `deleted`.
- `received` is true for a share someone uploaded in answer to one of your reverse share invites.
- Links use the application URL from the server's settings.

---

## Who am I

**GET** `/me`

Returns who the token belongs to, what it may do, and the limits to respect when uploading.

```json
{
    "status": "success",
    "message": "OK",
    "data": {
        "user": { "id": 3, "name": "Sam", "email": "sam@example.com" },
        "token": {
            "name": "Build server",
            "abilities": ["shares:create"],
            "expires_at": "2027-03-08T10:00:00.000000Z"
        },
        "limits": {
            "max_share_size": 2147483648,
            "max_request_size": 4294967296,
            "max_expiry_days": 30,
            "default_expiry_days": 7
        },
        "uploads": {
            "tus_endpoint": "https://files.example.com/files/"
        }
    }
}
```

- `max_share_size` is in bytes. `null` means no limit.
- `max_request_size` is the most PHP takes in one `POST /shares` request, in bytes. A proxy in front of it can allow less: the web server in the Erugo image stops at 500 MB. Send anything bigger through the resumable upload endpoint.
- `max_expiry_days` can be `null`, for no maximum.

---

## Create a share

**POST** `/shares` (scope `shares:create`)

Send the files as `multipart/form-data`. The answer has the share link.

| Field | Type | Description |
|-------|------|-------------|
| `file` | file | One file |
| `files[]` | files | Several files, up to 500 |
| `upload_ids[]` | strings | Instead of files: uploads already sent through the resumable upload endpoint (see below) |
| `name` | string | Optional. Up to 255 characters |
| `description` | string | Optional. Up to 500 characters |
| `expires_in` | string | Optional. A number and a unit: `30m`, `12h`, `7d`, `2w` |
| `expires_at` | date | Optional. A date and time instead of `expires_in` |
| `password` | string | Optional. People need it to open the share |
| `download_limit` | integer | Optional. How many times the share can be downloaded |
| `recipients[n][email]` | string | Optional. Up to 20 people to email the link to |
| `recipients[n][name]` | string | Optional. The name to greet them with |

Send `file`, `files[]` or `upload_ids[]`, one of the three. Leave out both expiry fields to get the server's default expiry time. Nothing can expire later than the server's maximum expiry time, also not with an admin's token.

Files sent together all land in the top folder of the share. Two files with the same name are both kept: the second becomes `name (2).ext`.

**Response (201):**

```json
{
    "status": "success",
    "message": "Share created",
    "url": "https://files.example.com/shares/quiet-river-fox-lamp",
    "data": {
        "share": { ... }
    }
}
```

`url` is also at the top level, so tools that read a single field from the response can find it.

**Errors:** `403` for a restricted account, `413` when the files are over the maximum share size, `422` for a bad field, `400` when an upload ID isn't a finished upload of yours.

### Large files

One `POST /shares` request has to fit in what the server takes in one go (see `max_request_size` above), and it starts again from zero if the connection drops. For big files, upload through the resumable endpoint first. It speaks the [tus protocol](https://tus.io), which most languages have a client for, and takes the same token.

1. Upload each file to `uploads.tus_endpoint` from `GET /me` (`/files/`) with the header `Authorization: Bearer <api_token>` and the tus metadata `filename` (and `filetype` if you know it). The token needs `shares:create`. The upload has to say how big it is when it starts (`Upload-Length`), and the size counts against the maximum share size.
2. The last part of the upload URL tus gives you is the upload ID.
3. Call `POST /shares` with `upload_ids[]` and any of the other fields.

Only the account that made an upload can turn it into a share. Uploads that are never used are cleaned up after a week.

---

## List your shares

**GET** `/shares` (scope `shares:read`)

Newest first.

| Parameter | Type | Description |
|-----------|------|-------------|
| `page` | integer | Page number, from 1 |
| `per_page` | integer | 1 to 100. Default 25 |
| `include_deleted` | boolean | Also list shares whose files have been deleted |

```json
{
    "status": "success",
    "message": "Shares",
    "data": {
        "shares": [ { ... } ],
        "pagination": { "page": 1, "per_page": 25, "total": 3, "last_page": 1 }
    }
}
```

## Get one share

**GET** `/shares/{id}` (scope `shares:read`)

`id` is the number, not the `long_id`. Returns `data.share`.

---

## Expire a share

**POST** `/shares/{id}/expire` (scope `shares:manage`)

The link stops working now. The files are kept for as long as the server keeps expired shares, so the share can still be extended.

## Extend a share

**POST** `/shares/{id}/extend` (scope `shares:manage`)

| Field | Type | Description |
|-------|------|-------------|
| `expires_in` | string | Added to the current expiry date, or to now if the share has expired. Default `7d` |
| `expires_at` | date | Set the expiry date instead |

`422` if the new date is past the server's maximum expiry time, counted from now.

## Set a download limit

**POST** `/shares/{id}/download-limit` (scope `shares:manage`)

| Field | Type | Description |
|-------|------|-------------|
| `download_limit` | integer or null | How many downloads in total. `null` removes the limit |

## Delete a share

**DELETE** `/shares/{id}` (scope `shares:manage`)

Works like deleting a share in My Shares: the link stops working straight away and the share's `status` becomes `pending_deletion`. The server removes the files in its next cleanup, after which the status is `deleted`. Calling `DELETE` on a `deleted` share removes its record as well.

---

## Send a reverse share invite

**POST** `/reverse-shares/invites` (scope `reverse-shares:create`)

Emails someone a link they can use to upload files to you. The server must have reverse shares turned on.

```json
{
    "recipient_name": "Kim",
    "recipient_email": "kim@example.com",
    "message": "Please send me the signed contract"
}
```

What they upload shows up in `GET /shares` with `received: true`.

---

## Examples

### Upload a file and print the link

```sh
curl -sS https://files.example.com/api/v1/shares \
  -H "Authorization: Bearer $ERUGO_TOKEN" \
  -H "Accept: application/json" \
  -F "file=@./build.zip" \
  -F "expires_in=7d" \
  | jq -r .url
```

Several files, with a password:

```sh
curl -sS https://files.example.com/api/v1/shares \
  -H "Authorization: Bearer $ERUGO_TOKEN" \
  -H "Accept: application/json" \
  -F "files[]=@./report.pdf" \
  -F "files[]=@./figures.zip" \
  -F "name=Q4 report" \
  --form-string "password=$SHARE_PASSWORD" \
  | jq -r .url
```

### ShareX

Save this as `erugo.sxcu` with your own address and token, then open it with ShareX. Give the token only the `shares:create` scope. Versions of ShareX before 14 write the last two lines as `$json:url$` and `$json:message$`.

```json
{
  "Version": "15.0.0",
  "Name": "Erugo",
  "DestinationType": "ImageUploader, TextUploader, FileUploader",
  "RequestMethod": "POST",
  "RequestURL": "https://files.example.com/api/v1/shares",
  "Headers": {
    "Authorization": "Bearer erugo_your_token_here",
    "Accept": "application/json"
  },
  "Body": "MultipartFormData",
  "Arguments": {
    "expires_in": "7d"
  },
  "FileFormName": "file",
  "URL": "{json:url}",
  "ErrorMessage": "{json:message}"
}
```

### GitHub Actions

Share a build artifact and put the link in the job summary. Keep the token in a repository secret.

```yaml
- name: Share the build
  env:
    ERUGO_URL: https://files.example.com
    ERUGO_TOKEN: ${{ secrets.ERUGO_TOKEN }}
  run: |
    url=$(curl -sS --fail-with-body "$ERUGO_URL/api/v1/shares" \
      -H "Authorization: Bearer $ERUGO_TOKEN" \
      -H "Accept: application/json" \
      -F "file=@dist/app.zip" \
      -F "name=Build ${GITHUB_SHA::7}" \
      -F "expires_in=14d" | jq -r .url)
    echo "Download: $url" >> "$GITHUB_STEP_SUMMARY"
```

### Clean up after yourself

Expire a share once it is no longer needed (the token needs `shares:manage`):

```sh
curl -sS -X POST https://files.example.com/api/v1/shares/42/expire \
  -H "Authorization: Bearer $ERUGO_TOKEN" \
  -H "Accept: application/json"
```

---

## Managing tokens from the web app

These are the endpoints the profile page uses. They take a browser session, never an API token.

| Method | Endpoint | Description |
|--------|----------|-------------|
| GET | `/api/users/me/api-tokens` | List your tokens, with whether tokens are turned on and which scopes exist |
| POST | `/api/users/me/api-tokens` | Create a token: `name`, `abilities[]`, optional `expires_in_days`, and `password` if you have one. The answer has `data.plain_text_token`, once |
| DELETE | `/api/users/me/api-tokens/{id}` | Revoke one of your tokens |
| DELETE | `/api/users/{id}/api-tokens` | Admin only: revoke all of a user's tokens |
