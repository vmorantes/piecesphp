<?php
//Generado por bin/manual: se edita el .md (src/app/manual/framework/en/14-programas-externos.md).
defined("BASEPATH") or die("<h1>El script no puede ser accedido directamente</h1>");
?>
<p>An external program, such as an AI assistant or an automation, can use the platform on your behalf if you give it an <strong>API key</strong>.</p>
<div class="ui styled fluid accordion" data-section-accordion>
<h2 class="active title" id="what-a-key-is"><span role="button" tabindex="0" aria-expanded="true" aria-controls="what-a-key-is-contenido"><i class="dropdown icon" aria-hidden="true"></i>What a key is</span></h2>
<div class="active content" id="what-a-key-is-contenido">
<p>A key is like a password made for a single program:</p>
<ul>
<li><strong>It acts on your behalf.</strong> It can never do more than you can do in the panel. If you lose a permission, so does the key.</li>
<li><strong>It only uses the tools you tick</strong> when you create it: searching publications, reading a list, creating a record…</li>
<li><strong>It expires</strong> on the day you choose, and you can cancel it earlier.</li>
<li>Whatever the program does with it is done in your name.</li>
</ul>
<p>Make one key for each program. That way, if one is lost, you cancel that one and the others keep working.</p>
</div>
<?php if (\MySpace\Controllers\MySpaceController::manualSectionVisible(['my-space-admin-user-security'])): ?>
<h2 class="title" id="create-a-key"><span role="button" tabindex="0" aria-expanded="false" aria-controls="create-a-key-contenido"><i class="dropdown icon" aria-hidden="true"></i>Create a key</span></h2>
<div class="content" id="create-a-key-contenido">
<p>In your name menu, at the top right, choose <strong>“Security”</strong> and open the <strong>“API keys”</strong> tab. If you do not see it,
your user type cannot create keys: which types can is decided by whoever manages the platform. Whoever manages the keys, or already has one,
sees it even if they cannot create keys, and it says so. It does not appear while someone is impersonating you either.</p>
<p><img class="ui image" alt="Your API keys" src="<?= escape_html(\MySpace\MySpaceRoutes::staticRoute('manual/es/my-space-admin-user-security-claves.webp')); ?>"></p>
<ol>
<li><strong>“Name”</strong>: what it is for, for example “Weekly report”.</li>
<li><strong>“Tools”</strong>: tick the ones the program needs, and no more. Only the ones your user type can grant appear. Those that change data carry the
   <strong>“Writes”</strong> label: the program creates, edits or deletes <strong>at once, without asking you to confirm</strong>.</li>
<li><strong>“Expires on”</strong>: required. The <strong>“30 days”</strong>, <strong>“1 year”</strong> and <strong>“50 years”</strong> buttons fill it in for you.</li>
<li><strong>“Your password”</strong> or, if you have two-step verification on, the <strong>“Code from your two-factor app or security code”</strong>: it confirms it is
   you. If you get it wrong, the system says so and creates nothing.</li>
<li>Click <strong>“Create key”</strong>.</li>
</ol>
</div>
<?php endif; ?>
<?php if (\MySpace\Controllers\MySpaceController::manualSectionVisible(['my-space-admin-user-security'])): ?>
<h2 class="title" id="copy-the-key-and-connect-the-program"><span role="button" tabindex="0" aria-expanded="false" aria-controls="copy-the-key-and-connect-the-program-contenido"><i class="dropdown icon" aria-hidden="true"></i>Copy the key and connect the program</span></h2>
<div class="content" id="copy-the-key-and-connect-the-program-contenido">
<p>When it is created, the <strong>“Your API key”</strong> window opens with three details:</p>
<table class="ui celled table">
<thead>
<tr>
<th>Detail</th>
<th>What it is for</th>
</tr>
</thead>
<tbody>
<tr>
<td>Key</td>
<td>The secret. Click <strong>“Copy”</strong> and keep it somewhere safe.</td>
</tr>
<tr>
<td>Address (POST)</td>
<td>The platform address the program must call.</td>
</tr>
<tr>
<td>Header</td>
<td>How it must send the key: <code>Authorization: Bearer</code> followed by the key.</td>
</tr>
</tbody>
</table>
<div class="ui warning message">
<div class="header">The key is shown only once</div>
<p>After you click <strong>“I have saved it”</strong> it cannot be seen again. If you lose it, cancel it and create another.</p>
</div>
<p>To connect the program:</p>
<ol>
<li>Check that it supports <strong>MCP</strong> servers at a web address, with a custom header. That is what the platform speaks; the program's
   documentation says so, often as “remote MCP server”.</li>
<li>In its settings, add a new server and paste the <strong>Address (POST)</strong>.</li>
<li>Where it asks for authorization, enter the <strong>Header</strong> with your key. If it only asks for a “token”, paste the key alone.</li>
<li>Ask it to show the available tools: the ones you ticked appear. Afterwards, on your tab, the key no longer says <strong>“Never”</strong> under <strong>“Last
   used”</strong>.</li>
</ol>
<p>A web page open in a browser cannot use the key: the platform only accepts it from a program.</p>
<p><strong>If a tool needs files</strong>, the program receives a single-use link to upload them. It can pass the link on to you: it opens in the browser, you
choose the files and the action is done on your behalf. The link expires: after 30 minutes, unless the
administrator set another limit.</p>
</div>
<?php endif; ?>
<?php if (\MySpace\Controllers\MySpaceController::manualSectionVisible(['my-space-admin-user-security'])): ?>
<h2 class="title" id="see-your-keys-and-cancel-them"><span role="button" tabindex="0" aria-expanded="false" aria-controls="see-your-keys-and-cancel-them-contenido"><i class="dropdown icon" aria-hidden="true"></i>See your keys and cancel them</span></h2>
<div class="content" id="see-your-keys-and-cancel-them-contenido">
<p>The tab lists your keys with their tools, their <strong>status</strong> (<strong>“Live”</strong>, <strong>“Expired”</strong> or <strong>“Revoked”</strong>), when it <strong>expires</strong>, its <strong>last used</strong>
time and how many requests it has made today.</p>
<p><strong>“Revoke”</strong>, on a live key, cancels it for good, after you confirm: the program using it loses access. Do it as soon as you stop using a program
or suspect that someone else has the key.</p>
<div class="ui warning message">
<div class="header">When they are cancelled on their own</div>
<p>Changing your password or using <strong>“Close the other sessions”</strong> revokes all your live keys, and the programs stop working until you create
new ones. The same happens if an administrator changes your password or closes all your sessions. Closing a single session, or signing out,
does not revoke them.</p>
</div>
</div>
<?php endif; ?>
<?php if (\MySpace\Controllers\MySpaceController::manualSectionVisible(['my-space-admin-user-security'])): ?>
<h2 class="title" id="if-the-program-does-not-connect"><span role="button" tabindex="0" aria-expanded="false" aria-controls="if-the-program-does-not-connect-contenido"><i class="dropdown icon" aria-hidden="true"></i>If the program does not connect</span></h2>
<div class="content" id="if-the-program-does-not-connect-contenido">
<table class="ui celled table">
<thead>
<tr>
<th>What happens</th>
<th>What to check</th>
</tr>
</thead>
<tbody>
<tr>
<td>It says the key is not valid (401)</td>
<td>That it was copied whole and without spaces, that it is still <strong>“Live”</strong> and that your account is active.</td>
</tr>
<tr>
<td>It says there are too many requests (429)</td>
<td>Each key allows 60 calls per minute and 5,000 per day. It also happens after many attempts with a wrong key: wait an hour.</td>
</tr>
<tr>
<td>It cannot find a tool</td>
<td>You did not tick it for the key, or your user type can no longer grant it. The tools of a key cannot be changed: create another.</td>
</tr>
<tr>
<td>It says you have no permission</td>
<td>You cannot do it in the panel either.</td>
</tr>
</tbody>
</table>
</div>
<?php endif; ?>
<?php if (\MySpace\Controllers\MySpaceController::manualSectionVisible(['api-keys-admin-list'])): ?>
<h2 class="title" id="manage-the-platform-s-keys"><span role="button" tabindex="0" aria-expanded="false" aria-controls="manage-the-platform-s-keys-contenido"><i class="dropdown icon" aria-hidden="true"></i>Manage the platform's keys</span></h2>
<div class="content" id="manage-the-platform-s-keys-contenido">
<p>Use the gears button on the top bar, <strong>“System settings” › “System” › “API keys”</strong>. The screen has two tabs: <strong>“Keys”</strong> and <strong>“What each
type can do”</strong>. If there are tools that none of those who create keys can use, a notice at the top says which ones and which type they
would have to be given to.</p>
<p><img class="ui image" alt="API keys" src="<?= escape_html(\MySpace\MySpaceRoutes::staticRoute('manual/es/api-keys-admin-list.webp')); ?>"></p>
<h3 class="ui header">Keys</h3>
<p>This is the table of keys. Root sees all of them; everyone else sees their own (marked <strong>“Yours”</strong>) and those of users ranked below them. The
search box (<strong>“Name, owner or tool”</strong>) finds tools by their internal name (for example, <code>publications_search</code>), not by the title shown in the
table.</p>
<p>A key that does not expire shows <strong>“No expiry”</strong>, and one that was never used shows <strong>“Never”</strong> under <strong>“Last used”</strong>. Under <strong>“Actions”</strong>:</p>
<ul>
<li><strong>“Activity”</strong> opens the <strong>“Key activity”</strong> window: at the top, how many calls the key has made this minute and today against its limit, and
  below it what happened with the key, with its <strong>Date</strong> and <strong>What happened</strong>.</li>
<li><strong>“Revoke”</strong>, only on live keys, asks for confirmation: the program using the key loses access and this cannot be undone.</li>
</ul>
<p>The secret of a key is never shown here: whoever created it saw it once.</p>
<h3 class="ui header">What each type can do</h3>
<p>This is the policy: for each user type, a <strong>“Can create keys”</strong> switch and one checkbox for each tool that type can grant to a key. One the type
cannot use because of its permissions appears switched off, with the note <strong>“this type has no permission for this tool”</strong>.</p>
<p>Root decides the policy. The general administrator sees it as read-only, with a notice that says so, and can still see the activity of the keys
and revoke them.</p>
<ul>
<li>While nothing is saved, the screen warns <strong>“Not saved: the factory defaults apply.”</strong>: only root creates keys, and each type can carry the
  tools its permissions grant.</li>
<li>Under <strong>“File uploads”</strong> you choose the <strong>“Maximum size of each file (MB)”</strong> and the <strong>“Upload link lifetime (minutes)”</strong>: how big the files a
  tool asks for can be and how long the link to upload them lasts.</li>
<li><strong>“Save”</strong> leaves the policy as you see it. If the change makes some live key lose tools, the screen shows it (<strong>“Keys that lose tools”</strong>) and
  you have to confirm with <strong>“Save anyway”</strong>. The key stays live, but it can no longer use what was removed.</li>
<li><strong>“Back to factory defaults”</strong> deletes the saved policy, with confirmation. It only appears when one is saved, and only to root.</li>
</ul>
<p>If the policy is set by the server configuration of this installation, the tab can only be viewed and says so in a notice.</p>
</div>
<?php endif; ?>
</div>
