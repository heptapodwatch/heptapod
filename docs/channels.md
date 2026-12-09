---
title: Notification channels
description: Connect Slack, Discord, Google Chat, Microsoft Teams, Telegram, Pushover or ntfy to Heptapod and test delivery.
---

Heptapod connects directly to your chat and push tools using a bot token or webhook URL you create. Because self-hosted instances do not share a central OAuth callback, your credentials stay inside your own instance.

Add any channel under **Settings → Notifications** (team), **Settings → My notifications** (personal), or **Client → Notifications** (client) using **Add channel**, then select **Send test** to verify it. For email channels, see [email setup](./email-and-client-updates.md#email-setup). For generic JSON webhooks, see [webhook receivers](./webhook-receivers.md).

## Before you start

Every HTTP-based chat and push channel shares the same delivery safeguards:

- **Timeouts and limits:** Outbound requests use a 5-second connect timeout and a 20-second total timeout, do not follow redirects, and cap provider responses at 1 MiB.
- **Secret length:** Saved tokens and secrets must be at least 4 characters long (generic webhooks require at least 32 characters).
- **Private networks (SSRF protection):** Heptapod blocks delivery to private, loopback, link-local, and cloud metadata IP addresses by default. To reach a self-hosted service on a private network (such as ntfy or Mattermost), the instance Owner must list its exact host name or IP in `HEPTAPOD_DELIVERY_PRIVATE_HOSTS` (see [configuration](./deploy/configuration.md)).
- **HTTPS requirement:** **Slack webhook**, **Discord webhook**, and **Google Chat** always require `https://`, even for hosts in `HEPTAPOD_DELIVERY_PRIVATE_HOSTS`. **ntfy** and **Microsoft Teams** require `https://` for public hosts and allow plain `http://` only for private hosts listed in `HEPTAPOD_DELIVERY_PRIVATE_HOSTS`.

If a test fails, the channel sheet shows the provider's error message. Failed alert deliveries show the same reason in the incident's **Timeline**.

## Slack

Posts to a Slack channel using a Slack app bot token and channel ID.

1. Open `https://api.slack.com/apps` and choose **Create New App → Blank app**, then pick a name and workspace.
2. Under **OAuth & Permissions → Bot Token Scopes**, add `chat:write`.
3. Select **Install to Workspace** and click **Allow**.
4. Copy the **Bot User OAuth Token** (`xoxb-…`). Leave token rotation off because rotated tokens expire after 12 hours.
5. In Slack, invite the bot to your target channel by typing `/invite @YourAppName`.
6. Click the channel name and copy its **Channel ID** (`C0123456789`).

Enter these values in Heptapod:

- **Channel:** The Slack channel ID (`C0123456789`).
- **Token:** Your Bot User OAuth Token (`xoxb-…`).

### Troubleshooting Slack

| Error shown in Heptapod        | Fix                                                               |
| ------------------------------ | ----------------------------------------------------------------- |
| `HTTP 200 — not_in_channel`    | Invite the app to the channel with `/invite @YourAppName`.        |
| `HTTP 200 — channel_not_found` | Verify the channel ID; private channels require the invite.       |
| `HTTP 200 — invalid_auth`      | Copy the Bot User OAuth Token again from **OAuth & Permissions**. |

## Slack webhook

Posts to Slack or any Slack-compatible incoming webhook (such as Mattermost) using a single HTTPS URL. Slack renders Block Kit blocks; Mattermost falls back cleanly to the plain `text` payload.

1. In Slack, enable **Incoming Webhooks** for an app and select **Add New Webhook to Workspace** (or create an incoming webhook in Mattermost under **Integrations → Incoming Webhooks**).
2. Choose the target channel and copy the generated `https://` webhook URL.

Enter this value in Heptapod:

- **Webhook URL:** Any valid `https://` incoming webhook URL (up to 2,048 characters), such as `https://hooks.slack.com/services/…` or your Mattermost HTTPS webhook URL.

Plain `http://` URLs are rejected. If your Slack-compatible server runs on a private network over HTTPS, ask the instance Owner to add its host to `HEPTAPOD_DELIVERY_PRIVATE_HOSTS`.

## Discord

Posts rich embeds to a Discord channel using a bot token and channel ID.

1. Open `https://discord.com/developers/applications` and select **New Application**.
2. Copy the **Application ID** from **General Information**.
3. Open **Bot**, select **Reset Token**, and copy the bot token.
4. Visit `https://discord.com/oauth2/authorize?client_id=APPLICATION_ID&scope=bot&permissions=19456` with your Application ID, pick your server, and select **Authorize** (requires **Manage Server**). This grants View Channels, Send Messages, and Embed Links.
5. In Discord, enable **User Settings → Advanced → Developer Mode**.
6. Right-click the target channel and select **Copy Channel ID**.

Enter these values in Heptapod:

- **Channel:** The numeric channel ID (`123456789012345678`).
- **Token:** The bot token alone, without a `Bot` prefix.

### Troubleshooting Discord

| Error shown in Heptapod                                    | Fix                                                            |
| ---------------------------------------------------------- | -------------------------------------------------------------- |
| `HTTP 403 — RequestException — 50001; Missing Access`      | Authorize the bot again or allow its role to view the channel. |
| `HTTP 403 — RequestException — 50013; Missing Permissions` | Grant **Send Messages** and **Embed Links** in that channel.   |
| `HTTP 401 — RequestException — 0; 401: Unauthorized`       | Reset the bot token in Discord and paste the new token.        |

## Discord webhook

Posts rich embeds to a Discord channel without creating a bot application.

1. In Discord, open **Edit Channel → Integrations → Webhooks** on the target channel.
2. Select **New Webhook**, name it, and click **Copy Webhook URL**.

Enter this value in Heptapod:

- **Webhook URL:** An `https://` Discord webhook URL on `discord.com`, `ptb.discord.com`, `canary.discord.com`, or `discordapp.com` matching `/api/webhooks/<id>/<token>` (or `/api/vN/webhooks/<id>/<token>`).

## Google Chat

Posts alert cards to a Google Chat space using an incoming webhook.

1. Open the target space in Google Chat, click the space name, and open **Apps & integrations → Webhooks**.
2. Select **Add webhook**, give it a name, and copy the webhook URL.

Enter this value in Heptapod:

- **Webhook URL:** An `https://chat.googleapis.com/v1/spaces/<space>/messages` URL that includes both `key` and `token` query parameters.

## Microsoft Teams

Posts alerts through a Microsoft Teams Workflows webhook. Older Office 365 Connector URLs do not work.

1. In Teams, open **Workflows** and choose **Send webhook alerts to a channel**. Avoid the "from specific people" and "from people in an org" templates.
2. Select the team and channel, then select **Save**.
3. Copy the generated webhook URL from the workflow details page.

Enter this value in Heptapod:

- **URL:** The Workflows `https://` webhook URL.

### Troubleshooting Microsoft Teams

| Error shown in Heptapod             | Fix                                                                                                       |
| ----------------------------------- | --------------------------------------------------------------------------------------------------------- |
| `Use an HTTPS address. …`           | Copy the `https://` URL from the workflow's details page.                                                 |
| `HTTP 429 — RequestException`       | Teams is rate-limiting requests. Wait a minute and send another test.                                     |
| Other `HTTP 4xx — RequestException` | Verify the URL, confirm the workflow is turned on, and repair its connection (or recreate it if deleted). |
| Test accepted, nothing in Teams     | Inspect the workflow's run history inside Teams **Workflows**.                                            |

## Telegram

Sends alerts to a Telegram group or channel through a Telegram bot.

1. Message `@BotFather` with `/newbot`, follow the prompts, and copy the bot token.
2. Add the bot to your group, or add it as an admin with permission to post in a channel.
3. In a group, send `/start@your_bot_name`. In a channel, publish any message.
4. Open `https://api.telegram.org/bot<token>/getUpdates` in your browser (keep the URL private because it contains your token), find the matching `"title"`, and copy its `"chat":{"id":…}` number.

Enter these values in Heptapod:

- **Chat ID:** The numeric chat ID. Group and channel IDs are negative (for example, `-1001234567890`); keep the leading `-`.
- **Token:** The bot token (`123456789:AA…`).

### Troubleshooting Telegram

| Error shown in Heptapod                                     | Fix                                                                              |
| ----------------------------------------------------------- | -------------------------------------------------------------------------------- |
| `HTTP 400 — RequestException — Bad Request: chat not found` | Check the chat ID and confirm the bot is still a member of the group or channel. |
| `HTTP 400 — … group chat was upgraded to a supergroup chat` | Repeat steps 3–4 to copy the new ID starting with `-100`.                        |
| `HTTP 401 — RequestException — Unauthorized`                | Send `/token` to `@BotFather` and paste the new token into Heptapod.             |

## Pushover

Sends mobile and desktop push notifications through Pushover.

1. Sign in at `https://pushover.net` and copy **Your User Key** from the dashboard.
2. Select **Create an Application/API Token**, name it, and copy the token.
3. Install the Pushover app on your devices and sign in.

Enter these values in Heptapod:

- **User key:** Your 30-character user or group key.
- **Token:** Your 30-character application API token.

If Heptapod returns `HTTP 400 — RequestException`, check whether the message reports an invalid user identifier or token and copy that value again from Pushover.

## ntfy

Publishes notifications to a hosted (`https://ntfy.sh`) or self-hosted ntfy topic.

1. Choose your ntfy server URL and pick a hard-to-guess topic name (anyone who knows an unprotected topic name can subscribe to it).
2. Subscribe to that topic in the ntfy app.
3. For a protected topic, generate an access token under **Account** in the ntfy web app.

Enter these values in Heptapod:

- **Server:** Base server URL without the topic path (for example, `https://ntfy.sh`).
- **Topic:** Topic name using letters, digits, `_`, or `-` (up to 64 characters).
- **Token:** Optional access token (`tk_…`) with write permission on the topic.

### Troubleshooting ntfy

| Error shown in Heptapod                       | Fix                                                                                                |
| --------------------------------------------- | -------------------------------------------------------------------------------------------------- |
| `HTTP 403 — RequestException — forbidden`     | Add an access token with write permission for the topic.                                           |
| `HTTP 401 — RequestException — unauthorized`  | Generate a fresh access token in ntfy and paste it in Heptapod.                                    |
| `Not sent: … private, loopback, link-local …` | Add the private ntfy host to `HEPTAPOD_DELIVERY_PRIVATE_HOSTS`.                                    |
| `Use an HTTPS address. …`                     | Use `https://`, or list the private host in `HEPTAPOD_DELIVERY_PRIVATE_HOSTS` for plain `http://`. |
