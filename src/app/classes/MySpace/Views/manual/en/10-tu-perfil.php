<?php
//Generado por bin/manual: se edita el .md (src/app/manual/framework/en/10-tu-perfil.md).
defined("BASEPATH") or die("<h1>El script no puede ser accedido directamente</h1>");
?>
<p>Everything about your account is in your name menu, at the top right.</p>
<h2 class="ui header" id="your-details">Your details</h2>
<p>Choose <strong>“Edit account”</strong>: your account opens in a side panel. Change what you need and save.</p>
<h2 class="ui header" id="your-password">Your password</h2>
<p>Choose <strong>“Change password”</strong>. To change it, the system first asks for your current password.</p>
<?php if (\MySpace\Controllers\MySpaceController::manualSectionVisible(['my-space-admin-user-security'])): ?>
<h2 class="ui header" id="your-account-security">Your account security</h2>
<p>In your user menu, choose <strong>“Security”</strong>: next to it you see whether your two-step verification is <strong>“Active”</strong> or
<strong>“Inactive”</strong>. The <strong>“Security”</strong> screen opens on the two-step verification tab. On the <strong>“My sessions”</strong> tab you see
the sessions open with your account. For each one you can <strong>“Close”</strong> the one you do not recognize or <strong>“Extend”</strong> your
own, and <strong>“Close the other sessions”</strong> closes all of them except the one you are using.</p>
<p><img class="ui image" alt="Your account security" src="<?= escape_html(\MySpace\MySpaceRoutes::staticRoute('manual/es/my-space-admin-user-security.webp')); ?>"></p>
<?php endif; ?>
<?php if (\MySpace\Controllers\MySpaceController::manualSectionVisible(['my-space-admin-user-security'])): ?>
<h2 class="ui header" id="your-api-keys">Your API keys</h2>
<p>An API key lets an external program use, on your behalf, the platform tools you choose. Treat it like a password. In
<strong>“Security”</strong> the <strong>“API keys”</strong> tab appears if your user type can create keys, if you manage the platform's keys or if you
already have one; otherwise the tab does not appear. If you cannot create keys, it says so: which types can is decided by
whoever manages the key policy. It does not appear while someone is impersonating you either.</p>
<p>The tab lists your keys with their <strong>status</strong> (<strong>Live</strong>, <strong>Expired</strong> or <strong>Revoked</strong>), when it <strong>expires</strong>, its <strong>last
used</strong> time (or <strong>“Never”</strong>) and how many requests it has made today. On each live key, <strong>“Revoke”</strong> (asks for
confirmation): the program using it loses access.</p>
<h3 class="ui header">Create a key</h3>
<p>Under <strong>“Create key”</strong>:</p>
<ol>
<li><strong>“Name”</strong>: what it is for, for example “Weekly report”.</li>
<li><strong>“Tools”</strong>: tick the ones the program will be able to use. Only the ones your user type can grant appear. Those
   that change data carry the <strong>“Writes”</strong> label.</li>
<li><strong>“Expires on”</strong>: required; you choose it. The <strong>“30 days”</strong>, <strong>“1 year”</strong> and <strong>“50 years”</strong> buttons fill it in for
   you.</li>
<li><strong>Your password</strong> or, if you have two-step verification on, the <strong>“Code from your two-factor app or security
   code”</strong>. It is asked to confirm it is you. If you get it wrong, the system says so and creates nothing.</li>
</ol>
<p>Click <strong>“Create key”</strong>. The <strong>“Your API key”</strong> window opens with the secret, the <strong>“Address (POST)”</strong> the program must
call and the <strong>“Header”</strong> it must send. <strong>The secret is shown only once</strong>: click <strong>“Copy”</strong> and keep it somewhere safe.
If you lose it there is no way to recover it: revoke the key and create another. When done, <strong>“I have saved it”</strong>
closes the window.</p>
<div class="ui warning message">
<div class="header">When your keys are revoked on their own</div>
<p>Changing your password or using <strong>“Close the other sessions”</strong> revokes all your live keys; the programs using them
stop working until you create new ones. Closing a single session, or signing out, does not revoke them.</p>
</div>
<?php endif; ?>
