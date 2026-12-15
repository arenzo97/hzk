# Microsoft 365

Microsoft 365 provides two features that share one app registration: [sign-in](#sign-in-with-microsoft-365) for editors and portal members, and [sending email](#sending-email-with-microsoft-365) for the app's own emails. To test sign-in locally you need HTTPS; see [Local HTTPS](../local-https.md).

## Sign in with Microsoft 365

Editors can sign in with their Microsoft 365 work account instead of a password. Only super admins can configure it. While it is on, the login page shows just the Microsoft 365 button; **Try another way** (`/login/password`) opens the password form, which keeps working for everyone.

1. In Microsoft Entra, register an app. Single-tenant is recommended.
2. Under **Authentication**, add a **Web** platform with all three redirect URIs:

   | Used for | Redirect URI |
   |---|---|
   | Signing in | `https://admin.<domain>/auth/oauth/callback/microsoft` |
   | Linking from a user's profile | `https://admin.<domain>/integrations/microsoft/link/callback` |
   | Signing in to the portal | `https://portal.<domain>/auth/oauth/callback/microsoft` |

3. Under **API permissions**, add the delegated permissions `openid`, `profile`, `email` and `User.Read`.
4. Under **Certificates & secrets**, create a client secret and note its expiry date.
5. In the admin panel, go to **Settings → Integrations → Microsoft 365 → Set up**. The setup wizard shows the redirect URIs to copy, then asks for the client ID, client secret, secret expiry date, tenant ID(s), email domains and the default role for new users. Leave **Turn on now** on to let people sign in straight away.

Once it is set up, the Microsoft 365 card opens its page. Each section (connection, who can sign in, new users) has an **Edit** button for changing just that part; a blank secret keeps the stored one. The page also has **Turn on sign-in** / **Turn off sign-in**, **Run setup again**, the redirect URIs and the number of linked users.

Things to know:

- Personal Microsoft accounts are always refused. Only the tenants you list can sign in.
- Email domains are required when "create accounts on first sign-in" is on and the default role can edit content.
- The client secret is stored encrypted with `APP_KEY`. When you rotate `APP_KEY`, set `APP_PREVIOUS_KEYS` to the old key so the stored secret stays readable; otherwise Microsoft sign-in switches itself off (password login keeps working) until you enter the secret again (Edit on the Connection section of its integration page).
- Enter the secret's expiry date and renew the secret before it lapses. A **Secret expires soon** badge shows within 30 days.
- Users can link or unlink their Microsoft account from their own profile.
- Microsoft sign-in on the portal only signs in accounts that already exist. It never creates accounts or assigns roles.

## Sending email with Microsoft 365

The app's emails (password resets, account notices) can go out through Microsoft Graph from a mailbox in your Microsoft 365 organisation. It uses the same app registration as sign-in, has its own on/off switch, and is meant for a handful of admin emails, not bulk mail.

1. Set up [Sign in with Microsoft 365](#sign-in-with-microsoft-365) first (the connection is shared). Sign-in itself can stay off.
2. On the app registration, add the **application** permission Microsoft Graph **Mail.Send** and grant admin consent.
3. Create the sender, ideally a shared mailbox such as `noreply@<domain>` (no licence needed).
4. **Restrict the app to that mailbox.** Without this, the app can send as anyone in your organisation. The **How to set up email** panel on the integration page has the Exchange Online PowerShell commands.
5. On **Settings → Integrations → Microsoft 365**, edit the **Email** section (sender address, optional sender name, tenant ID), then **Send test email** and **Turn on email**. Turning it on sends a test email first and only switches on if it arrives.

How it behaves:

- `MAIL_MAILER=integrations` (the default) routes each email through Microsoft 365 while email is on, and through `MAIL_FALLBACK_MAILER` (default `log`) otherwise. Set `MAIL_MAILER` to another mailer, such as `smtp`, to bypass the integration.
- Emails are always sent as the configured sender; `MAIL_FROM_ADDRESS` only applies to the fallback.
- Network errors, timeouts, rate limiting and Microsoft server errors are retried up to 3 times (after 0.5s, 1s and 2s). Permission and secret errors fail straight away. Emails are sent while the page waits, so no queue worker is needed.
- The **Email** section shows the last successful send, or the last failure with Microsoft's error while it is the most recent outcome.
- An expired client secret stops sign-in and email together.
- **Upgrading an existing install:** run `php artisan migrate`, and change `MAIL_MAILER=log` (the old `.env.example` value) to `MAIL_MAILER=integrations` in `backend/.env`. Mail settings belong there, not in the repo-root `.env`, which only Docker Compose reads and does not pass to Laravel. Until you do, the Email section shows a warning and app emails keep going to the log.
