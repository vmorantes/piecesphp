<?php
//Generado por bin/manual: se edita el .md (src/app/manual/framework/en/84-configuracion-sistema.md).
defined("BASEPATH") or die("<h1>El script no puede ser accedido directamente</h1>");
?>
<p>Security, backup, permission and API key options. To get there, use the gear button in the top bar,
<strong>“System settings” › “System”</strong>, and then the screen by its name.</p>
<?php if (\MySpace\Controllers\MySpaceController::manualSectionVisible(['configurations-system-security'])): ?>
<h2 class="ui header" id="security">Security</h2>
<p>Go to <strong>“Security”</strong>. It gathers the platform's security options. At the end, <strong>“Cancel”</strong> or
<strong>“Save”</strong>.</p>
<p><img class="ui image" alt="Security" src="<?= escape_html(\MySpace\MySpaceRoutes::staticRoute('manual/es/configurations-system-security.webp')); ?>"></p>
<table class="ui celled table">
<thead>
<tr>
<th>Field</th>
<th>Required</th>
<th>Purpose</th>
</tr>
</thead>
<tbody>
<tr>
<td>Use user IP to encrypt session token</td>
<td>No</td>
<td>The session is tied to the IP address it was started from. If the user's IP changes (for example, when switching from wifi to mobile data), they will have to sign in again.</td>
</tr>
<tr>
<td>Hide the placeholder app_key warning in the panel</td>
<td>No</td>
<td>The warning appears when the key that encrypts the data (app_key) is still the sample one that comes with the installation. Hide it only if you know why it is kept that way.</td>
</tr>
<tr>
<td>Days without activity that close the session</td>
<td>Yes</td>
<td>How many days without activity close the session. With 0 it does not expire from inactivity.</td>
</tr>
<tr>
<td>Days since it was opened that close it (cap)</td>
<td>Yes</td>
<td>How many days, counted from when it was opened, close the session. With 0 there is no cap.</td>
</tr>
</tbody>
</table>
<h3 class="ui header">Trusted proxies</h3>
<p>Only root sees it. You need it if the platform is behind an intermediary (a proxy, a load balancer or a content delivery
network such as Cloudflare): without it, every visit arrives with that intermediary's IP, and the login brakes would stop
everyone at once. With the list empty, the platform uses the connection IP, as always.</p>
<p>The section shows what the platform sees now: <strong>“Connection IP (REMOTE_ADDR)”</strong>, what the <code>X-Forwarded-For</code> and
<code>X-Real-IP</code> headers bring (“(not received)” if they don't come) and the <strong>“Visitor IP the platform uses”</strong>. If the
connection comes from a private or local address with <code>X-Forwarded-For</code> and the list is empty, a warning says so above:
there is an intermediary the platform does not know yet.</p>
<p>How to get the list:</p>
<ul>
<li><strong>The intermediary is on the same machine</strong> (for example, an nginx in front of Apache, as HestiaCP usually sets up): open the panel and
  look at the “Connection IP”; if it is the server's or <code>127.0.0.1</code>/<code>::1</code> and <code>X-Forwarded-For</code> brings another one,
  click <strong>“Add this IP to the list”</strong> and then <strong>“Save”</strong>. The button is only available when the request comes with
  <code>X-Forwarded-For</code>; if the connection IP is public, it asks for confirmation, because it could be yours and not the
  intermediary's.</li>
<li><strong>A content delivery network (CDN)</strong>: the provider publishes its IP ranges (Cloudflare, at <code>cloudflare.com/ips</code>). Copy
  each range on its own line.</li>
<li><strong>A load balancer or a proxy from your provider</strong>: ask them for its IPs or ranges.</li>
</ul>
<p>One IP or CIDR range per line. A range that covers every address (<code>0.0.0.0/0</code>, <code>::/0</code>) is not accepted: anyone could
then make up their IP. With “Use the user's IP to encrypt the session token” on, changing the list closes once the
session of whoever comes in through the proxies you add or remove. To empty the list, delete every line and save.</p>
<?php endif; ?>
<?php if (\MySpace\Controllers\MySpaceController::manualSectionVisible(['configurations-system-backups'])): ?>
<h2 class="ui header" id="backups">Backups</h2>
<p>Go to <strong>“Backups”</strong>. It sets how often the database is backed up, how many backups are kept and which tables
are saved without their rows. At the end, <strong>“Cancel”</strong> or <strong>“Save”</strong>.</p>
<p><img class="ui image" alt="Backups" src="<?= escape_html(\MySpace\MySpaceRoutes::staticRoute('manual/es/configurations-system-backups.webp')); ?>"></p>
<p>With the saved policy, the screen calculates how many backups would be kept and how many would be deleted. Files
the system did not write are never touched.</p>
<table class="ui celled table">
<thead>
<tr>
<th>Field</th>
<th>Required</th>
<th>Purpose</th>
</tr>
</thead>
<tbody>
<tr>
<td>Back up the database automatically</td>
<td>No</td>
<td>When off, no new backup is made and none is deleted either.</td>
</tr>
<tr>
<td>How many minutes apart</td>
<td>Yes</td>
<td>The backup is made when the latest one reaches this age; 1440 is one day (from 60 to 10080).</td>
</tr>
<tr>
<td>Keep the latest</td>
<td>Yes</td>
<td>The most recent ones, always (from 1 to 1000).</td>
</tr>
<tr>
<td>Delete the backups that are left over</td>
<td>No</td>
<td>Deletion only happens after a successful backup, and only for what the system wrote. When off, all are kept.</td>
</tr>
<tr>
<td>One backup a day, for</td>
<td>Yes</td>
<td>Days with a backup that are kept; 0 turns this level off.</td>
</tr>
<tr>
<td>One a week, for</td>
<td>Yes</td>
<td>Weeks with a backup that are kept; 0 turns this level off.</td>
</tr>
<tr>
<td>One a month, for</td>
<td>Yes</td>
<td>Months with a backup that are kept; 0 turns this level off.</td>
</tr>
<tr>
<td>Tables exported without their rows</td>
<td>No</td>
<td>One checkbox per table.</td>
</tr>
</tbody>
</table>
<div class="ui warning message">
<div class="header">Tables without their rows</div>
<p>The table is saved with its structure, but empty: when restoring, its data does NOT come back. It is useful to keep
sensitive data from leaving the server.</p>
</div>
<?php endif; ?>
<?php if (\MySpace\Controllers\MySpaceController::manualSectionVisible(['configurations-system-routes'])): ?>
<h2 class="ui header" id="routes-and-permissions">Routes and permissions</h2>
<p>Go to <strong>“Routes and permissions”</strong>. It is a reference table: which routes exist and which user types can use each
one. It has the columns <strong>Name</strong>, <strong>Route</strong>, <strong>Controller</strong> and <strong>Roles with access</strong>.</p>
<p><img class="ui image" alt="Routes and permissions" src="<?= escape_html(\MySpace\MySpaceRoutes::staticRoute('manual/es/configurations-system-routes.webp')); ?>"></p>
<?php endif; ?>
<?php if (\MySpace\Controllers\MySpaceController::manualSectionVisible(['api-keys-admin-list'])): ?>
<h2 class="ui header" id="api-keys">API keys</h2>
<p>Go to <strong>“API keys”</strong>. An API key lets an external program use, on behalf of a person, the platform tools that person
has granted it; it can never do more than that person can do in the panel. Here you see the keys that exist and who
can create them and with which tools, which root decides. The screen has two tabs: <strong>“Keys”</strong> and <strong>“What each type can do”</strong>.</p>
<p><img class="ui image" alt="API keys" src="<?= escape_html(\MySpace\MySpaceRoutes::staticRoute('manual/es/api-keys-admin-list.webp')); ?>"></p>
<h3 class="ui header">Keys</h3>
<p>This is the table of keys. Root sees all of them; everyone else sees their own (marked <strong>“Yours”</strong>) and those of users
ranked below them. The search box (<strong>“Name, owner or tool”</strong>) finds tools by their internal name (for example,
<code>publications_search</code>), not by the title shown in the table. The columns are <strong>No. and name</strong>, <strong>Owner</strong>, <strong>Tools</strong>,
<strong>Status</strong>, <strong>Expiry</strong>, <strong>Last used</strong>, <strong>Created</strong> and <strong>Actions</strong>.</p>
<p>The <strong>status</strong> of a key is <strong>“Live”</strong>, <strong>“Expired”</strong> or <strong>“Revoked”</strong>. A key that does not expire shows
<strong>“No expiry”</strong>, and one that was never used shows <strong>“Never”</strong> under <strong>“Last used”</strong>.</p>
<p>Under <strong>“Actions”</strong>:</p>
<ul>
<li><strong>“Activity”</strong> opens the <strong>“Key activity”</strong> window: at the top, how many calls the key has made this minute and
  today against its limit, and below it the list of what happened with the key, with its <strong>Date</strong> and <strong>What
  happened</strong>. If nothing is recorded, it says <strong>“This key has no recorded activity.”</strong>. <strong>“Close”</strong> goes back to the
  table.</li>
<li><strong>“Revoke”</strong> (only on live keys) asks for confirmation: the program using the key loses access and this cannot be
  undone.</li>
</ul>
<div class="ui info message">
<div class="header">A key is only seen whole when it is created</div>
<p>The secret of a key is never shown here, only its name and its owner. Whoever created it saw it once, at the moment
of creation.</p>
</div>
<h3 class="ui header">What each type can do</h3>
<p>This is the policy: for each user type, a <strong>“Can create keys”</strong> switch and one checkbox for each tool that type can
grant to a key. A tool the type cannot use because of its permissions appears switched off, with the note
<strong>“this type has no permission for this tool”</strong>.</p>
<p>Root decides the policy. The general administrator sees it as read-only, with a notice that says so, and can still see the
activity of the keys and revoke them.</p>
<ul>
<li>While nothing is saved, the screen warns <strong>“Not saved: the factory defaults apply.”</strong>: only root creates
  keys, and each type can carry the tools its permissions grant. What is checked is what the
  factory defaults grant today.</li>
<li><strong>“Save”</strong> leaves the policy as you see it. Before saving, if the change makes some live key lose tools, the screen
  shows it (<strong>“Keys that lose tools”</strong>) and you have to confirm with <strong>“Save anyway”</strong>. Tightening the policy switches
  off what was already issued without revoking it: the key is still there, but it can no longer use what was removed.</li>
<li><strong>“Back to factory defaults”</strong> deletes the saved policy, with confirmation, and each type can again do what its
  permissions grant. It only appears when a policy is saved, and only to root.</li>
</ul>
<p>If the policy is set by the server configuration of this installation, the tab can only be viewed and says so in a
notice.</p>
<p>Each person creates their own keys from <strong>“Security”</strong> in their account; it is explained in the <strong>Your profile</strong>
chapter.</p>
<?php endif; ?>
