---
titulo: External programs and API keys
rutas: [my-space-admin-user-security, api-keys-admin-list]
---

# External programs and API keys

An external program, such as an AI assistant or an automation, can use the platform on your behalf if you give it an **API key**.

## What a key is

A key is like a password made for a single program:

- **It acts on your behalf.** It can never do more than you can do in the panel. If you lose a permission, so does the key.
- **It only uses the tools you tick** when you create it: searching publications, reading a list, creating a record…
- **It expires** on the day you choose, and you can cancel it earlier.
- Whatever the program does with it is done in your name.

Make one key for each program. That way, if one is lost, you cancel that one and the others keep working.

## Create a key
<!-- ve: my-space-admin-user-security -->

In your name menu, at the top right, choose **“Security”** and open the **“API keys”** tab. If you do not see it,
your user type cannot create keys: which types can is decided by whoever manages the platform. Whoever manages the keys, or already has one,
sees it even if they cannot create keys, and it says so. It does not appear while someone is impersonating you either.

![Your API keys](img/my-space-admin-user-security-claves.webp)

1. **“Name”**: what it is for, for example “Weekly report”.
2. **“Tools”**: tick the ones the program needs, and no more. Only the ones your user type can grant appear. Those that change data carry the
   **“Writes”** label: the program creates, edits or deletes **at once, without asking you to confirm**.
3. **“Expires on”**: required. The **“30 days”**, **“1 year”** and **“50 years”** buttons fill it in for you.
4. **“Your password”** or, if you have two-step verification on, the **“Code from your two-factor app or security code”**: it confirms it is
   you. If you get it wrong, the system says so and creates nothing.
5. Click **“Create key”**.

## Copy the key and connect the program
<!-- ve: my-space-admin-user-security -->

When it is created, the **“Your API key”** window opens with three details:

| Detail | What it is for |
| --- | --- |
| Key | The secret. Click **“Copy”** and keep it somewhere safe. |
| Address (POST) | The platform address the program must call. |
| Header | How it must send the key: `Authorization: Bearer` followed by the key. |

!!! warning "The key is shown only once"
    After you click **“I have saved it”** it cannot be seen again. If you lose it, cancel it and create another.

To connect the program:

1. Check that it supports **MCP** servers at a web address, with a custom header. That is what the platform speaks; the program's
   documentation says so, often as “remote MCP server”.
2. In its settings, add a new server and paste the **Address (POST)**.
3. Where it asks for authorization, enter the **Header** with your key. If it only asks for a “token”, paste the key alone.
4. Ask it to show the available tools: the ones you ticked appear. Afterwards, on your tab, the key no longer says **“Never”** under **“Last
   used”**.

A web page open in a browser cannot use the key: the platform only accepts it from a program.

**If a tool needs files**, the program receives a single-use link to upload them. It can pass the link on to you: it opens in the browser, you
choose the files and the action is done on your behalf. The link expires: after 30 minutes, unless the
administrator set another limit.

## See your keys and cancel them
<!-- ve: my-space-admin-user-security -->

The tab lists your keys with their tools, their **status** (**“Live”**, **“Expired”** or **“Revoked”**), when it **expires**, its **last used**
time and how many requests it has made today.

**“Revoke”**, on a live key, cancels it for good, after you confirm: the program using it loses access. Do it as soon as you stop using a program
or suspect that someone else has the key.

!!! warning "When they are cancelled on their own"
    Changing your password or using **“Close the other sessions”** revokes all your live keys, and the programs stop working until you create
    new ones. The same happens if an administrator changes your password or closes all your sessions. Closing a single session, or signing out,
    does not revoke them.

## If the program does not connect
<!-- ve: my-space-admin-user-security -->

| What happens | What to check |
| --- | --- |
| It says the key is not valid (401) | That it was copied whole and without spaces, that it is still **“Live”** and that your account is active. |
| It says there are too many requests (429) | Each key allows 60 calls per minute and 5,000 per day. It also happens after many attempts with a wrong key: wait an hour. |
| It cannot find a tool | You did not tick it for the key, or your user type can no longer grant it. The tools of a key cannot be changed: create another. |
| It says you have no permission | You cannot do it in the panel either. |

## Manage the platform's keys
<!-- ve: api-keys-admin-list -->

Use the gears button on the top bar, **“System settings” › “System” › “API keys”**. The screen has two tabs: **“Keys”** and **“What each
type can do”**. If there are tools that none of those who create keys can use, a notice at the top says which ones and which type they
would have to be given to.

![API keys](img/api-keys-admin-list.webp)

### Keys

This is the table of keys. Root sees all of them; everyone else sees their own (marked **“Yours”**) and those of users ranked below them. The
search box (**“Name, owner or tool”**) finds tools by their internal name (for example, `publications_search`), not by the title shown in the
table.

A key that does not expire shows **“No expiry”**, and one that was never used shows **“Never”** under **“Last used”**. Under **“Actions”**:

- **“Activity”** opens the **“Key activity”** window: at the top, how many calls the key has made this minute and today against its limit, and
  below it what happened with the key, with its **Date** and **What happened**.
- **“Revoke”**, only on live keys, asks for confirmation: the program using the key loses access and this cannot be undone.

The secret of a key is never shown here: whoever created it saw it once.

### What each type can do

This is the policy: for each user type, a **“Can create keys”** switch and one checkbox for each tool that type can grant to a key. One the type
cannot use because of its permissions appears switched off, with the note **“this type has no permission for this tool”**.

Root decides the policy. The general administrator sees it as read-only, with a notice that says so, and can still see the activity of the keys
and revoke them.

- While nothing is saved, the screen warns **“Not saved: the factory defaults apply.”**: only root creates keys, and each type can carry the
  tools its permissions grant.
- Under **“File uploads”** you choose the **“Maximum size of each file (MB)”** and the **“Upload link lifetime (minutes)”**: how big the files a
  tool asks for can be and how long the link to upload them lasts.
- **“Save”** leaves the policy as you see it. If the change makes some live key lose tools, the screen shows it (**“Keys that lose tools”**) and
  you have to confirm with **“Save anyway”**. The key stays live, but it can no longer use what was removed.
- **“Back to factory defaults”** deletes the saved policy, with confirmation. It only appears when one is saved, and only to root.

If the policy is set by the server configuration of this installation, the tab can only be viewed and says so in a notice.
