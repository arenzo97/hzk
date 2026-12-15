# Facebook posts

A page can show the latest posts from one of your organisation's Facebook Pages, below its content. Only super admins can connect Facebook.

1. In Meta for Developers, create a **Business** app owned by your organisation's business portfolio.
2. Add **Facebook Login for Business** and create a configuration with token type **System-user access token**, expiry **Never**, assets **Pages**, and the permissions `pages_show_list` and `pages_read_engagement`.
3. Add the redirect URI `https://admin.<domain>/integrations/facebook/connect/callback` to **Valid OAuth Redirect URIs**.
4. In the admin panel, go to **Settings → Integrations → Facebook**. Enter the App ID, App secret and configuration ID, then click **Connect**.
5. The app can stay in **Development** mode. The person who clicks Connect needs a role on the app and admin access to the business portfolio.

To show posts, edit a page and pick a Facebook Page under **Facebook posts**. The feed appears below the page content (and on the homepage, if you pick one there). Pick **No Facebook posts** to remove it. **Section heading** sets the title above the posts for that page; leave it blank for "Latest from" and the Facebook Page's label.

How it behaves:

- Posts are cached for 10 minutes. If Facebook is down or slow, the last good posts keep showing and the page never waits long for Facebook.
- Post text is shown as plain text, cut at about 280 characters.
- Turning the integration off hides every feed; disconnecting keeps the page choices, so reconnecting restores them.
- Meta retires old Graph API versions after about two years. To move to a newer one, change `graph_version` in `backend/config/facebook.php`, or set `FACEBOOK_GRAPH_VERSION` in `backend/.env`.
