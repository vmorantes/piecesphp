---
titulo: Your profile
rutas: [users-form-profile, my-space-admin-user-security]
---

# Your profile

Everything about your account is in your name menu, at the top right.

## Your details

Choose **“Edit account”**: your account opens in a side panel. Change what you need and save.

## Your password

Choose **“Change password”**. To change it, the system first asks for your current password.

## Your account security
<!-- ve: my-space-admin-user-security -->

In your user menu, choose **“Security”**: next to it you see whether your two-step verification is **“Active”** or
**“Inactive”**. The **“Security”** screen opens on the two-step verification tab. On the **“My sessions”** tab you see
the sessions open with your account. For each one you can **“Close”** the one you do not recognize or **“Extend”** your
own, and **“Close the other sessions”** closes all of them except the one you are using.

![Your account security](img/my-space-admin-user-security.webp)

## Your API keys
<!-- ve: my-space-admin-user-security -->

An API key lets an external program use, on your behalf, the platform tools you choose. Treat it like a password. In
**“Security”** the **“API keys”** tab appears if your user type can create keys, if you manage the platform's keys or if you
already have one; otherwise the tab does not appear. If you cannot create keys, it says so: which types can is decided by
whoever manages the key policy. It does not appear while someone is impersonating you either.

The tab lists your keys with their **status** (**Live**, **Expired** or **Revoked**), when it **expires**, its **last
used** time (or **“Never”**) and how many requests it has made today. On each live key, **“Revoke”** (asks for
confirmation): the program using it loses access.

### Create a key

Under **“Create key”**:

1. **“Name”**: what it is for, for example “Weekly report”.
2. **“Tools”**: tick the ones the program will be able to use. Only the ones your user type can grant appear. Those
   that change data carry the **“Writes”** label.
3. **“Expires on”**: required; you choose it. The **“30 days”**, **“1 year”** and **“50 years”** buttons fill it in for
   you.
4. **Your password** or, if you have two-step verification on, the **“Code from your two-factor app or security
   code”**. It is asked to confirm it is you. If you get it wrong, the system says so and creates nothing.

Click **“Create key”**. The **“Your API key”** window opens with the secret, the **“Address (POST)”** the program must
call and the **“Header”** it must send. **The secret is shown only once**: click **“Copy”** and keep it somewhere safe.
If you lose it there is no way to recover it: revoke the key and create another. When done, **“I have saved it”**
closes the window.

!!! warning "When your keys are revoked on their own"
    Changing your password or using **“Close the other sessions”** revokes all your live keys; the programs using them
    stop working until you create new ones. Closing a single session, or signing out, does not revoke them.
