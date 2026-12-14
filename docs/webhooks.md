# Webhooks and notification channels

Erugo can tell another service when something happens to a share, without
email. You add a notification channel, pick the events you care about, and
Erugo sends each one over HTTP.

There are five kinds of channel:

| Type | Sends |
| --- | --- |
| Webhook | The event as JSON, for n8n, Home Assistant, Node-RED or your own code |
| ntfy | A push notification through an ntfy server |
| Gotify | A push notification through a Gotify server |
| Discord | A message in a Discord channel |
| Slack | A message in a Slack channel. Mattermost works too |

## Where to set them up

Your own channels are under **Settings → My Account → Notifications**. They
get the events for your shares.

Administrators also have **Settings → System settings → Notification
channels**. Channels added there belong to the server and get the events for
every user's shares. The same page has two settings:

- **Let users set up their own notification channels.** On by default. When
  it's off, only administrators can have channels, and channels users already
  have stop sending.
- **Let users' channels send to private addresses.** Off by default. See
  [Private addresses](#private-addresses).

Each user can have up to 20 channels, and so can the server.

Every channel has a **Send test notification** button. It sends a made-up
event straight away and tells you whether it arrived. It tests what is in the
form, so you can try a channel out before you add it.

## Events

| Event | When |
| --- | --- |
| `share.created` | A share is created: in the browser, in the mobile app, by cloning a share, or by a guest uploading through a reverse share invite |
| `share.downloaded` | Someone downloads a share. Sent at most once a minute for each share, so `download_count` can go up by more than one between two events. Resuming a broken download isn't a new download |
| `reverse_share.completed` | A guest has finished uploading through a reverse share invite. It goes to whoever sent the invite |
| `share.expiring` | A share is close to its expiry date. Sent once per share, the same number of days ahead as the expiry warning email, whether or not that email is turned on |

A guest's upload raises both `share.created` and `reverse_share.completed`.

The **Send test notification** button sends an event called `test`.

## Webhook requests

Erugo sends a `POST` with a JSON body:

```json
{
  "id": "0b0f7c3e-5a57-4d6b-9d0e-0f6f0b1c2a3d",
  "event": "share.downloaded",
  "created_at": "2026-12-07T14:05:09+00:00",
  "data": {
    "share": {
      "id": 42,
      "long_id": "quiet-river-1234",
      "name": "Holiday photos",
      "description": null,
      "url": "https://files.example.com/shares/quiet-river-1234",
      "expires_at": "2026-12-14T14:00:00+00:00",
      "created_at": "2026-12-07T14:00:00+00:00",
      "file_count": 12,
      "size": 48213377,
      "download_count": 3,
      "download_limit": null,
      "password_protected": false,
      "status": "ready"
    },
    "user": {
      "id": 7,
      "name": "Alex Example",
      "email": "alex@example.com"
    }
  }
}
```

- `id` is different for every delivery. If Erugo has to try a delivery again,
  the retry has the same `id`, so you can use it to ignore repeats.
- `created_at` is when the event happened, not when it was sent.
- `size` is in bytes.
- `download_count` is the count at the moment of the event, so on
  `share.downloaded` it includes that download.
- `user` is the share's owner. It is `null` if the owner's account has been
  deleted.
- The share's password is never sent, only whether it has one.

`reverse_share.completed` has one more object in `data`:

```json
"invite": {
  "id": 5,
  "recipient_name": "Gina Guest",
  "recipient_email": "gina@example.com"
}
```

There, `user` is the person who sent the invite.

### Headers

| Header | Value |
| --- | --- |
| `Content-Type` | `application/json` |
| `User-Agent` | `Erugo-Webhook` |
| `X-Erugo-Event` | The event name, for example `share.created` |
| `X-Erugo-Delivery` | The same value as `id` in the body |
| `X-Erugo-Timestamp` | When the request was sent, in Unix seconds |
| `X-Erugo-Signature` | `sha256=` and a signature. Only sent if the channel has a signing secret |
| `Authorization` | Whatever you put in the channel's Authorization header field, if anything |

### Answering

Answer with any `2xx` status within 10 seconds. Erugo doesn't read the body.

If your server doesn't answer, or answers with a `5xx`, `408` or `429`, Erugo
tries again after a minute and then after five more, three attempts in all.
Any other status counts as a failure and isn't retried. Redirects aren't
followed, so give the final address.

The channel's last result shows next to it in settings.

A channel that fails 15 times in a row is disabled, so a dead address doesn't
keep the server busy. Fix the address and enable the channel again in
settings. One send that works starts the count again.

### Checking the signature

Give the channel a signing secret and every request is signed with it. The
signature is an HMAC-SHA256 of the timestamp, a full stop and the raw body:

```
HMAC-SHA256(secret, "<X-Erugo-Timestamp>.<raw request body>")
```

written as hex after `sha256=`.

To check a request:

1. Read the body as raw bytes, before any JSON parsing. Parsing it and
   writing it out again can change it.
2. Work out the HMAC yourself and compare it with the header using a
   constant-time comparison.
3. Refuse requests whose timestamp is more than a few minutes old. That stops
   someone who captured a request from sending it again later.

In Node.js:

```js
const crypto = require('crypto')

function isFromErugo(rawBody, headers, secret) {
  const timestamp = headers['x-erugo-timestamp']
  const expected =
    'sha256=' + crypto.createHmac('sha256', secret).update(`${timestamp}.${rawBody}`).digest('hex')
  const given = headers['x-erugo-signature'] || ''

  const fresh = Math.abs(Date.now() / 1000 - Number(timestamp)) < 300
  const matches =
    given.length === expected.length && crypto.timingSafeEqual(Buffer.from(given), Buffer.from(expected))

  return fresh && matches
}
```

In PHP:

```php
$body = file_get_contents('php://input');
$timestamp = $_SERVER['HTTP_X_ERUGO_TIMESTAMP'] ?? '';
$expected = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);

$ok = hash_equals($expected, $_SERVER['HTTP_X_ERUGO_SIGNATURE'] ?? '')
    && abs(time() - (int) $timestamp) < 300;
```

## ntfy

Add a channel of type **ntfy**. Put in the server address (`https://ntfy.sh`,
or your own server) and the topic to publish to. If the topic needs sign-in,
add an access token, or a username and password. Priority is optional and
runs from 1 (lowest) to 5 (highest); leave it blank for ntfy's default.

The notification has a title such as "Share downloaded", a message such as
"“Holiday photos” was downloaded", and opens the share when you tap it.

On ntfy.sh anyone who knows the topic name can read it, so pick one that's
hard to guess.

## Gotify

In Gotify, go to **Apps**, create an application and copy its token. Add a
channel of type **Gotify** with your Gotify server's address and that token.
Priority is optional, from 0 to 10, and is 5 if you leave it blank.

Erugo posts to `<server address>/message`.

## Discord

In Discord, open the channel's settings, go to **Integrations → Webhooks**,
create a webhook and copy its URL. Add a channel of type **Discord** and paste
the URL in.

Each event arrives as an embed with the title, the message, a link to the
share, and its file count, size, downloads and expiry date.

## Slack

Create an [incoming webhook](https://api.slack.com/messaging/webhooks) for the
Slack channel you want and copy its URL. Add a channel of type **Slack or
Mattermost** and paste the URL in.

Mattermost's incoming webhooks take the same format, so the same channel type
works for them.

## Secrets

Tokens, passwords, signing secrets, and Discord and Slack webhook URLs are
stored encrypted and are never shown again after you save them. To change
one, type a new value. Leaving the field blank keeps the one that's saved.

If you change a channel's address, you have to type its token or password in
again. Otherwise the saved one would be sent to the new address.

## Private addresses

A channel makes the Erugo server send a request to an address someone typed
in. On a server with more than one user, that could be used to reach things
only the server can see: `localhost`, other containers, your home network.

So channels that belong to users who aren't administrators can only send to
addresses on the public internet. Erugo looks the host name up when the
channel is saved and again every time it sends, and refuses loopback, private
and link-local addresses (`127.0.0.0/8`, `10.0.0.0/8`, `172.16.0.0/12`,
`192.168.0.0/16`, `169.254.0.0/16`, `::1`, `fc00::/7`, `fe80::/10` and the
other reserved ranges).

Administrators' own channels and server-wide channels can send anywhere, so
ntfy or Gotify running next to Erugo works without changing anything.

To let every user reach private addresses, an administrator can turn on **Let
users' channels send to private addresses**. Only do that if you trust
everyone with an account.

Addresses have to start with `http://` or `https://` and can't have a
username and password in them (`https://user:pass@host`). Use the token,
password or Authorization header fields for that.

When a send fails, a user who isn't an administrator only sees a short
reason, such as "HTTP 500" or "Blocked address". Administrators also see the
start of what the other server answered.

## API

The settings pages use these endpoints, and you can too. All of them need you
to be signed in, and answer in the usual `status`, `message`, `data` form.

| Method | Path | Does |
| --- | --- | --- |
| `GET` | `/api/notification-channels` | List your channels, with the types and events there are |
| `POST` | `/api/notification-channels` | Add a channel |
| `PUT` | `/api/notification-channels/{id}` | Change a channel |
| `DELETE` | `/api/notification-channels/{id}` | Delete a channel |
| `POST` | `/api/notification-channels/{id}/test` | Send a test. Limited to 10 a minute |
| `POST` | `/api/notification-channels/test-draft` | Send a test for a channel that isn't saved. Takes the same body as adding one, and stores nothing. With `channel_id`, secrets you leave out are the ones saved on that channel. Shares the limit of 10 a minute |

Administrators have the same six under `/api/notification-channels/instance`
for the server-wide channels.

To add a channel:

```json
{
  "name": "n8n",
  "type": "webhook",
  "events": ["share.created", "share.downloaded"],
  "enabled": true,
  "config": {
    "url": "https://n8n.example.com/webhook/erugo",
    "secret": "a-long-random-string"
  }
}
```

What goes in `config` depends on the type:

| Type | Settings |
| --- | --- |
| `webhook` | `url`, `secret` (optional), `authorization` (optional) |
| `ntfy` | `url`, `topic`, `token` (optional), `username` (optional), `password` (optional), `priority` (optional, 1 to 5) |
| `gotify` | `url`, `token`, `priority` (optional, 0 to 10) |
| `discord` | `url` |
| `slack` | `url` |

A channel comes back with its secrets left out of `config`. `secrets` says
which ones are saved:

```json
{
  "id": 3,
  "scope": "user",
  "name": "n8n",
  "type": "webhook",
  "config": { "url": "https://n8n.example.com/webhook/erugo" },
  "secrets": { "secret": true, "authorization": false },
  "events": ["share.created", "share.downloaded"],
  "enabled": true,
  "last_status": "ok",
  "last_error": null,
  "last_sent_at": "2026-12-07T14:05:10+00:00"
}
```

When changing a channel, send only what you want to change. A secret you
leave out, or send blank, stays as it is. To remove one, name it in
`clear_secrets`, for example `{"clear_secrets": ["authorization"]}`. A
channel's type can't be changed.
