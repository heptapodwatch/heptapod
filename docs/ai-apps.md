---
title: Connect an AI app
description: Ask Claude, ChatGPT, Claude Code or Codex about your sites and incidents by connecting the app to your Heptapod account.
---

Connect an AI app to ask about your monitoring in your own words. The app signs in with your account, sees at most what you see, and cannot change anything.

You can ask, for example:

- "What is broken, and since when?"
- "List the broken links on example.com with the pages they are on."
- "Which certificates and domains expire in the next 30 days?"
- "How was the uptime of example.com last month?"
- "Which client has the most open incidents?"

The app can read sites, checks and their runs, incidents, broken links, uptime, upcoming expiries, maintenance windows, scheduled tasks, activity, clients and tags. It can also read [deploys](./deploys.md) while they are on. [Servers](./servers.md) are visible only to Owners and Admins whose connection covers all clients.

## Before you start

Where the app runs decides what it needs:

| App                                       | Your instance must be reachable from                                                 |
| ----------------------------------------- | ------------------------------------------------------------------------------------ |
| Claude (web, desktop and mobile), ChatGPT | The public internet, over HTTPS                                                      |
| Claude Code, Codex CLI                    | Your own machine. An instance behind a VPN works while you are connected to the VPN. |

Use the standard HTTPS port 443 for Claude. Its documentation requires it, and in our test an address on port 8443 did not work.

Behind a reverse proxy, also check:

- `TRUSTED_PROXIES` lists your proxy; see [Configuration](./deploy/configuration.md#core-and-reverse-proxy). Otherwise sign-in goes to an `http://` address and stops at the login page.
- The proxy passes `/api/mcp`, `/oauth/` and `/.well-known/oauth-` paths to Heptapod and keeps the `Authorization` header.

## Add Heptapod in the app

Every app needs the same address. Copy it from **Settings → API tokens**, under **Connect an AI app**. It is your instance URL followed by `/api/mcp`, for example `https://monitor.example.com/api/mcp`. If the address is missing there, an Owner [turned AI connections off](#turn-ai-connections-off).

After you add it, the app opens Heptapod in your browser, where you sign in and [allow the access](#allow-the-access).

### Claude

1. Open [Connectors](https://claude.ai/customize/connectors) in Claude and add a custom connector. On Team and Enterprise plans, an owner of the organization adds it first.
2. Enter the address. If Claude asks for the sign-in method, choose **OAuth** with **Automatic registration (DCR)**.
3. Connect it and allow the access in Heptapod.

Claude's help has the current steps for each plan: [custom connectors](https://support.claude.com/en/articles/11175166-get-started-with-custom-connectors-using-remote-mcp).

### ChatGPT

1. Open [Plugins](https://chatgpt.com/plugins) in ChatGPT on the web, select the plus button, then **Add custom MCP server**.
2. Enter a name and the address, choose **OAuth**, and create the plugin.
3. Allow the access in Heptapod, then install the plugin. Type `@` in a new chat to select it.

Your plan and workspace decide whether you may add one. OpenAI's help has the current steps: [custom MCP servers in ChatGPT](https://help.openai.com/en/articles/12584461-developer-mode-apps-and-full-mcp-connectors-in-chatgpt-beta).

### Claude Code

```sh
claude mcp add --transport http heptapod https://monitor.example.com/api/mcp
claude mcp login heptapod
```

`claude mcp list` then shows `heptapod` as connected. The first command covers the current project; add `--scope user` for all your projects. See the [Claude Code documentation](https://code.claude.com/docs/en/mcp).

### Codex

```sh
codex mcp add heptapod --url https://monitor.example.com/api/mcp
```

Codex starts the sign-in itself. To sign in again later, run `codex mcp login heptapod`. See the [Codex documentation](https://developers.openai.com/codex/mcp).

### Scripts and other clients

A client that cannot open a browser can send an [API token](./api.md#authentication-and-tokens) to the same address as `Authorization: Bearer <token>`. It can only read, and only what the token's abilities allow.

## Allow the access

Heptapod shows **Connect an AI app** each time an app connects. Select **Allow** only if you started this yourself. The app chooses its own name, so check the address under **Sends you back to**: it must belong to the app you are connecting. Apps on your own machine return to `localhost` or `127.0.0.1`.

The access is always read only. Under **Clients**, you choose what the app can see:

| Choice                                        | What the app sees                                                                    |
| --------------------------------------------- | ------------------------------------------------------------------------------------ |
| **All clients you can access, now and later** | Every client you have access to, including clients added later. This is the default. |
| **One client**                                | Only that client's sites, and no servers                                             |

To change the choice later, connect the app again. The new choice replaces the old one.

## See and end connections

**Settings → API tokens** lists your connections next to your API tokens, marked **AI app · read only**. Each row shows the client access and the last use. You see only your own connections.

To end one, select **End**, then **End connection**. The app loses access immediately. Removing Heptapod in the app does not end the connection here.

Claude Code registers as a new app at every login, so it can appear several times. Its earlier connections keep their access until you end them.

A connection also ends when:

- the app has not used it for 60 days
- you reset your password
- an Owner or Admin changes your role or client access, or removes your account
- it reaches the maximum token age, if the server sets `SANCTUM_EXPIRATION`

## Turn AI connections off

AI connections are on by default. To turn them off for everyone, an Owner clears **Allow AI connections** under **Settings → General** and selects **Save**. All connections stop, and API tokens stop working at `/api/mcp`. Turning the setting on again brings the connections back.

## What the AI provider receives

Everything the app reads goes to its AI provider, such as Anthropic or OpenAI, under your agreement with them. That includes site addresses, client names, check results, error messages, and your name and email address.

- Internal incident notes and site notes are sent only when the app asks for them. Heptapod tells it to do so only at your request.
- Ping addresses of scheduled tasks are never sent. Stored secrets, such as secret request headers, are masked.
- Heptapod itself sends nothing to an AI provider until a connected app asks.

:::caution
Text from monitored websites, such as link texts and error messages, can contain instructions aimed at an AI. Heptapod tells the app to treat it as data, but an app can still be misled.
:::

## Limits

| What                           | Limit                                                                     |
| ------------------------------ | ------------------------------------------------------------------------- |
| Reads by the app               | 60 per minute per user, shared with your other connections and API tokens |
| Requests from one IP address   | 60 per minute                                                             |
| New app registrations          | 10 per minute from one IP address                                         |
| Activity and upcoming expiries | 90 days back or ahead                                                     |

One question can take several reads. Hosted apps can share IP addresses with other people who use the same provider. If the app reports too many requests, wait a minute and ask again.

## If connecting fails

| What you see                                     | What to do                                                                                                  |
| ------------------------------------------------ | ----------------------------------------------------------------------------------------------------------- |
| The app cannot reach the address or gets a `404` | Check the `/api/mcp` ending, that **Allow AI connections** is on, and that the app can reach your instance. |
| Sign-in stops at the login page                  | Set `TRUSTED_PROXIES` to your reverse proxy.                                                                |
| "This connection request does not work"          | Remove Heptapod in the app and add it again.                                                                |
| "This connection request has expired"            | Start the connection again in the app.                                                                      |
