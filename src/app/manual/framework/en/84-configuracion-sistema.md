---
titulo: System settings
rutas: [configurations-system-security, configurations-system-backups, configurations-system-routes, api-keys-admin-list]
---

# System settings

Security, backup, permission and API key options. To get there, use the gear button in the top bar,
**“System settings” › “System”**, and then the screen by its name.

## Security
<!-- ve: configurations-system-security -->

Go to **“Security”**. It gathers the platform's security options. At the end, **“Cancel”** or
**“Save”**.

![Security](img/configurations-system-security.webp)

| Field | Required | Purpose |
| --- | --- | --- |
| Use user IP to encrypt session token | No | The session is tied to the IP address it was started from. If the user's IP changes (for example, when switching from wifi to mobile data), they will have to sign in again. |
| Hide the placeholder app_key warning in the panel | No | The warning appears when the key that encrypts the data (app_key) is still the sample one that comes with the installation. Hide it only if you know why it is kept that way. |
| Days without activity that close the session | Yes | How many days without activity close the session. With 0 it does not expire from inactivity. |
| Days since it was opened that close it (cap) | Yes | How many days, counted from when it was opened, close the session. With 0 there is no cap. |

### Trusted proxies

Only root sees it. You need it if the platform is behind an intermediary (a proxy, a load balancer or a content delivery
network such as Cloudflare): without it, every visit arrives with that intermediary's IP, and the login brakes would stop
everyone at once. With the list empty, the platform uses the connection IP, as always.

The section shows what the platform sees now: **“Connection IP (REMOTE_ADDR)”**, what the `X-Forwarded-For` and
`X-Real-IP` headers bring (“(not received)” if they don't come) and the **“Visitor IP the platform uses”**. If the
connection comes from a private or local address with `X-Forwarded-For` and the list is empty, a warning says so above:
there is an intermediary the platform does not know yet.

How to get the list:

- **The intermediary is on the same machine** (for example, an nginx in front of Apache, as HestiaCP usually sets up): open the panel and
  look at the “Connection IP”; if it is the server's or `127.0.0.1`/`::1` and `X-Forwarded-For` brings another one,
  click **“Add this IP to the list”** and then **“Save”**. The button is only available when the request comes with
  `X-Forwarded-For`; if the connection IP is public, it asks for confirmation, because it could be yours and not the
  intermediary's.
- **A content delivery network (CDN)**: the provider publishes its IP ranges (Cloudflare, at `cloudflare.com/ips`). Copy
  each range on its own line.
- **A load balancer or a proxy from your provider**: ask them for its IPs or ranges.

One IP or CIDR range per line. A range that covers every address (`0.0.0.0/0`, `::/0`) is not accepted: anyone could
then make up their IP. With “Use the user's IP to encrypt the session token” on, changing the list closes once the
session of whoever comes in through the proxies you add or remove. To empty the list, delete every line and save.

## Backups
<!-- ve: configurations-system-backups -->

Go to **“Backups”**. It sets how often the database is backed up, how many backups are kept and which tables
are saved without their rows. At the end, **“Cancel”** or **“Save”**.

![Backups](img/configurations-system-backups.webp)

With the saved policy, the screen calculates how many backups would be kept and how many would be deleted. Files
the system did not write are never touched.

| Field | Required | Purpose |
| --- | --- | --- |
| Back up the database automatically | No | When off, no new backup is made and none is deleted either. |
| How many minutes apart | Yes | The backup is made when the latest one reaches this age; 1440 is one day (from 60 to 10080). |
| Keep the latest | Yes | The most recent ones, always (from 1 to 1000). |
| Delete the backups that are left over | No | Deletion only happens after a successful backup, and only for what the system wrote. When off, all are kept. |
| One backup a day, for | Yes | Days with a backup that are kept; 0 turns this level off. |
| One a week, for | Yes | Weeks with a backup that are kept; 0 turns this level off. |
| One a month, for | Yes | Months with a backup that are kept; 0 turns this level off. |
| Tables exported without their rows | No | One checkbox per table. |

!!! warning "Tables without their rows"
    The table is saved with its structure, but empty: when restoring, its data does NOT come back. It is useful to keep
    sensitive data from leaving the server.

## Routes and permissions
<!-- ve: configurations-system-routes -->

Go to **“Routes and permissions”**. It is a reference table: which routes exist and which user types can use each
one. It has the columns **Name**, **Route**, **Controller** and **Roles with access**.

![Routes and permissions](img/configurations-system-routes.webp)

## API keys
<!-- ve: api-keys-admin-list -->

Go to **“API keys”**. An API key lets an external program use, on behalf of a person, the platform tools that person
has granted it; it can never do more than that person can do in the panel. Here you see the keys that exist and who
can create them and with which tools, which root decides. The screen has two tabs: **“Keys”** and **“What each type can do”**.

![API keys](img/api-keys-admin-list.webp)

### Keys

This is the table of keys. Root sees all of them; everyone else sees their own (marked **“Yours”**) and those of users
ranked below them. The search box (**“Name, owner or tool”**) finds tools by their internal name (for example,
`publications_search`), not by the title shown in the table. The columns are **No. and name**, **Owner**, **Tools**,
**Status**, **Expiry**, **Last used**, **Created** and **Actions**.

The **status** of a key is **“Live”**, **“Expired”** or **“Revoked”**. A key that does not expire shows
**“No expiry”**, and one that was never used shows **“Never”** under **“Last used”**.

Under **“Actions”**:

- **“Activity”** opens the **“Key activity”** window: at the top, how many calls the key has made this minute and
  today against its limit, and below it the list of what happened with the key, with its **Date** and **What
  happened**. If nothing is recorded, it says **“This key has no recorded activity.”**. **“Close”** goes back to the
  table.
- **“Revoke”** (only on live keys) asks for confirmation: the program using the key loses access and this cannot be
  undone.

!!! note "A key is only seen whole when it is created"
    The secret of a key is never shown here, only its name and its owner. Whoever created it saw it once, at the moment
    of creation.

### What each type can do

This is the policy: for each user type, a **“Can create keys”** switch and one checkbox for each tool that type can
grant to a key. A tool the type cannot use because of its permissions appears switched off, with the note
**“this type has no permission for this tool”**.

Root decides the policy. The general administrator sees it as read-only, with a notice that says so, and can still see the
activity of the keys and revoke them.

- While nothing is saved, the screen warns **“Not saved: the factory defaults apply.”**: only root creates
  keys, and each type can carry the tools its permissions grant. What is checked is what the
  factory defaults grant today.
- **“Save”** leaves the policy as you see it. Before saving, if the change makes some live key lose tools, the screen
  shows it (**“Keys that lose tools”**) and you have to confirm with **“Save anyway”**. Tightening the policy switches
  off what was already issued without revoking it: the key is still there, but it can no longer use what was removed.
- **“Back to factory defaults”** deletes the saved policy, with confirmation, and each type can again do what its
  permissions grant. It only appears when a policy is saved, and only to root.

If the policy is set by the server configuration of this installation, the tab can only be viewed and says so in a
notice.

Each person creates their own keys from **“Security”** in their account; it is explained in the **Your profile**
chapter.
