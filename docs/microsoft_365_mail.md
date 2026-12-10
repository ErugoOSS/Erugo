# Sending email with Microsoft 365 (Microsoft Graph)

Erugo can send its email through Microsoft 365 with the Microsoft Graph API instead of SMTP. Erugo then signs in as an app registration in Microsoft Entra ID with a client secret, not with a mailbox password.

Use this if your mail is in Exchange Online. Microsoft is turning off SMTP AUTH with passwords (basic authentication) for Exchange Online: it is off by default for existing tenants from the end of December 2026, and Microsoft will announce the date it is removed for good in the second half of 2027. See [Updated Exchange Online SMTP AUTH Basic Authentication Deprecation Timeline](https://techcommunity.microsoft.com/blog/Exchange/updated-exchange-online-smtp-auth-basic-authentication-deprecation-timeline/4489835) on the Exchange Team blog.

In the examples below, `contoso.com` is your organisation and `noreply@contoso.com` is the mailbox Erugo sends as.

## What you need

- A mailbox for Erugo to send as, for example `noreply@contoso.com`. A shared mailbox is enough; it needs no licence.
- Someone who can create app registrations in Microsoft Entra ID and, for the recommended setup, an Exchange administrator.
- Erugo must be able to reach `login.microsoftonline.com` and `graph.microsoft.com` over HTTPS.

## 1. Register an app in Microsoft Entra ID

1. In the [Microsoft Entra admin center](https://entra.microsoft.com), go to **Identity › Applications › App registrations › New registration**.
2. Name it, for example `Erugo mail`. Leave **Accounts in this organizational directory only**. No redirect URI is needed.
3. On the app's **Overview** page, note the **Application (client) ID** and the **Directory (tenant) ID**.

## 2. Create a client secret

1. In the app registration, go to **Certificates & secrets › Client secrets › New client secret**.
2. Choose an expiry (at most 24 months) and add it.
3. Copy the secret's **Value** straight away; it is shown only once. The **Secret ID** next to it is not the secret.

**Client secrets expire.** When the secret expires, Erugo can no longer send any email (the test email then says the secret has expired). Put a reminder in your calendar a few weeks before the expiry date, create a new secret, save it in Erugo, send a test email, and only then delete the old secret.

## 3. Allow the app to send as the mailbox

There are two ways. **Use the first one if you can:** it lets the app send only as the one mailbox Erugo uses.

### Recommended: Exchange RBAC for Applications, limited to one mailbox

With [Role Based Access Control for Applications in Exchange Online](https://learn.microsoft.com/en-us/exchange/permissions-exo/application-rbac) the app gets the Exchange role **Application Mail.Send** for one mailbox only. Do **not** add the Microsoft Graph permission `Mail.Send` to the app registration as well: permissions from Entra ID and from Exchange add up, so a tenant-wide `Mail.Send` in Entra ID would let the app send as every mailbox again.

You need the IDs of the app's **service principal**: in the Entra admin center go to **Identity › Applications › Enterprise applications**, open the app, and note its **Application ID** (the same as the client ID) and its **Object ID** (this is *not* the object ID shown under App registrations).

In [Exchange Online PowerShell](https://learn.microsoft.com/en-us/powershell/exchange/connect-to-exchange-online-powershell) (`Connect-ExchangeOnline`):

```powershell
# Make the app known to Exchange
New-ServicePrincipal -AppId <Application ID> -ObjectId <Enterprise application Object ID> -DisplayName "Erugo mail"

# A scope that contains only the sender mailbox
New-ManagementScope -Name "Erugo sender" -RecipientRestrictionFilter "PrimarySmtpAddress -eq 'noreply@contoso.com'"

# Let the app send as the mailboxes in that scope
New-ManagementRoleAssignment -App <Application ID> -Role "Application Mail.Send" -CustomResourceScope "Erugo sender"

# Check: InScope should be True for the sender ...
Test-ServicePrincipalAuthorization -Identity <Application ID> -Resource noreply@contoso.com
# ... and False for any other mailbox
Test-ServicePrincipalAuthorization -Identity <Application ID> -Resource someone.else@contoso.com
```

Exchange caches app permissions: a new assignment can take from 30 minutes up to 2 hours before Graph accepts mail for the mailbox. Until then the test email fails with "not allowed to send as".

What this looks like in practice (tested against a Microsoft 365 tenant set up this way): the access token Erugo gets has no `roles` claim, because the app registration has no Microsoft Graph application permissions in Entra ID. Sending as the sender mailbox works. Sending as any other mailbox is refused by Graph with HTTP 403 `ErrorAccessDenied` ("Access is denied. Check credentials and try again."; the inner error says the application has no permissions granted), and Erugo shows "The app is not allowed to send as …". A mailbox that doesn't exist gives HTTP 404 `ErrorInvalidUser`.

If you used an [application access policy](https://learn.microsoft.com/en-us/graph/auth-limit-mailbox-access) for this before: Microsoft says RBAC for Applications replaces application access policies.

### Alternative: Microsoft Graph application permission Mail.Send (whole tenant)

1. In the app registration, go to **API permissions › Add a permission › Microsoft Graph › Application permissions**, pick **Mail.Send** and add it.
2. Select **Grant admin consent for contoso**.

This is quicker, but the app can then send as **any** mailbox in your organisation, and anyone who can change Erugo's mail settings (Erugo admins) can make Erugo send as any address. Use it only if you can't use the scoped setup above.

## 4. Set up Erugo

In Erugo, open **Settings › System › SMTP**:

| Field | Value |
|-------|-------|
| Send email with | Microsoft 365 (Graph API) |
| Tenant ID | The Directory (tenant) ID, or a domain of the tenant such as `contoso.onmicrosoft.com` |
| Client ID | The Application (client) ID |
| Client secret | The secret's Value |
| Sender mailbox | `noreply@contoso.com` |

Save, then press **Send test email**. Once a client secret is saved, changing the tenant ID, client ID or sender mailbox needs the client secret typed in again, because Erugo admins never see the stored one. Erugo sends a test email to your own address with the saved settings and shows Microsoft's answer if it fails.

Mail sent this way is not kept in the mailbox's Sent Items. Erugo's emails are sent as HTML. The From address is always the sender mailbox, and recipients see the mailbox's **display name** from Microsoft 365 as the sender name (Exchange uses it in place of the name Erugo sends), so give the mailbox the name you want people to see, for example `Erugo`. The SMTP *Sender name* and *Sender address* settings are not used.

The same settings are available to the app API under `/settings/smtp` (see [settings_api.md](settings_api.md)).

## When the test email fails

| Erugo says | What to check |
|------------|---------------|
| Microsoft 365 does not know this tenant | The tenant ID or domain name. |
| No app with this client ID exists in the tenant | The client ID, and that tenant ID and client ID belong together. |
| The client secret is wrong | Use the secret's **Value**, not its Secret ID. |
| The client secret has expired | Create a new secret (step 2) and save it. |
| The app is not allowed to send as … | Step 3. With RBAC for Applications, check the scope with `Test-ServicePrincipalAuthorization` and wait up to 2 hours after a change. |
| Microsoft 365 cannot find the mailbox … | The sender mailbox address, and that it is a mailbox in Exchange Online (not on-premises only). |
| Microsoft 365 is limiting requests | Graph throttles busy mailboxes; wait for the time shown and try again. Queued emails (share notifications and the like) are tried again after the wait Microsoft asks for, up to the queue worker's retry limit. |
| Erugo cannot reach Microsoft 365 | The server's outgoing HTTPS connections (proxy, firewall, DNS). |

Erugo never writes the client secret or an access token to its logs or error messages, and the settings API only ever says whether a secret is saved.

## Notes

- Only the global Microsoft cloud (`login.microsoftonline.com`, `graph.microsoft.com`) is supported. National clouds (for example Microsoft 365 operated by 21Vianet, or US Government) use other addresses.
- Erugo keeps the access token in its cache until about five minutes before it expires, so a batch of emails needs one sign-in.
- Graph's own limits apply, for example the [Exchange Online sending limits](https://learn.microsoft.com/en-us/office365/servicedescriptions/exchange-online-service-description/exchange-online-limits#sending-limits).
