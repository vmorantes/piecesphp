<?php
//Generado por bin/manual: se edita el .md (src/app/manual/framework/en/50-usuarios.md).
defined("BASEPATH") or die("<h1>El script no puede ser accedido directamente</h1>");
?>
<p>Here you see who signs in to the panel, with what type of user and in what status, and you create or edit accounts.</p>
<?php if (\MySpace\Controllers\MySpaceController::manualSectionVisible(['users-list'])): ?>
<h2 class="ui header" id="the-users-list">The users list</h2>
<p>You get there with the gear button in the top bar: <strong>“System settings” › “User management” › “Users management”</strong>.</p>
<p><img class="ui image" alt="The users list" src="<?= escape_html(\MySpace\MySpaceRoutes::staticRoute('manual/es/users-list.webp')); ?>"></p>
<p>The list is divided into tabs by account status, and each one shows next to it how many accounts it has. It opens on <strong>Active</strong>:</p>
<ul>
<li><strong>Active</strong></li>
<li><strong>Inactive</strong></li>
<li><strong>All</strong></li>
<li><strong>Blocked by unsuccessful attempts</strong></li>
<li><strong>Pending approval</strong></li>
<li><strong>Not approved</strong></li>
</ul>
<p>The counters only count the accounts you can see: if you manage an organization, those of yours.</p>
<p>Each tab shows the accounts as cards: name, status (active or inactive), type, username, email and organization. At the top you choose how many to see in <strong>“Show … items”</strong> (12, 24 or 48) and search in <strong>“Search:”</strong>, which finds by name (also the full name, with first names and surnames), username, email or organization. At the bottom, the line <strong>“Viewing from … to … of … elements”</strong> and the pagination. The pencil button on each card, <strong>“Edit”</strong>, opens that account.</p>
<?php endif; ?>
<?php if (\MySpace\Controllers\MySpaceController::manualSectionVisible(['users-selection-create', 'users-form-create'])): ?>
<h2 class="ui header" id="add-a-user">Add a user</h2>
<p>Click <strong>“Add user”</strong>. First the system takes you to choose the type of user, among those you can create; once you choose it, the creation form for that type opens.</p>
<p><img class="ui image" alt="Add a user" src="<?= escape_html(\MySpace\MySpaceRoutes::staticRoute('manual/es/users-selection-create.webp')); ?>"></p>
<?php endif; ?>
<?php if (\MySpace\Controllers\MySpaceController::manualSectionVisible(['users-form-edit', 'users-form-create'])): ?>
<h2 class="ui header" id="add-and-edit">Add and edit</h2>
<p>The creation form and the edit form are almost the same. When editing, the title shows the person's name and type, and three tabs appear: <strong>Account</strong>, <strong>Profile picture</strong> and <strong>Sessions</strong>. When creating there are no tabs: only the form.</p>
<p><img class="ui image" alt="Add and edit" src="<?= escape_html(\MySpace\MySpaceRoutes::staticRoute('manual/es/users-form-edit.webp')); ?>"></p>
<table class="ui celled table">
<thead>
<tr>
<th class="left aligned">Field</th>
<th class="left aligned">Required</th>
<th class="left aligned">What it is for</th>
</tr>
</thead>
<tbody>
<tr>
<td class="left aligned">Base organization</td>
<td class="left aligned">Yes</td>
<td class="left aligned">The organization the user belongs to. If it was deleted, it shows as «(deleted)» and cannot be chosen: saving without changing it keeps it</td>
</tr>
<tr>
<td class="left aligned">First name</td>
<td class="left aligned">Yes</td>
<td class="left aligned"></td>
</tr>
<tr>
<td class="left aligned">Second name</td>
<td class="left aligned">No</td>
<td class="left aligned"></td>
</tr>
<tr>
<td class="left aligned">Surname</td>
<td class="left aligned">Yes</td>
<td class="left aligned"></td>
</tr>
<tr>
<td class="left aligned">Second surname</td>
<td class="left aligned">No</td>
<td class="left aligned"></td>
</tr>
<tr>
<td class="left aligned">Username</td>
<td class="left aligned">Yes</td>
<td class="left aligned">The name the person signs in with</td>
</tr>
<tr>
<td class="left aligned">E-mail</td>
<td class="left aligned">Yes</td>
<td class="left aligned">The person's email address</td>
</tr>
<tr>
<td class="left aligned">Password (when editing, “New password”)</td>
<td class="left aligned">When creating, yes; when editing, no</td>
<td class="left aligned">The access password. When editing, if you leave it empty it does not change</td>
</tr>
<tr>
<td class="left aligned">Confirm password</td>
<td class="left aligned">Same as the password</td>
<td class="left aligned">The password is repeated to avoid mistakes</td>
</tr>
<tr>
<td class="left aligned">Status</td>
<td class="left aligned">Yes</td>
<td class="left aligned">Whether the account is active or not</td>
</tr>
</tbody>
</table>
<p>Next to each password field there is a <strong>“Show password”</strong> button to see what you type. When you are done, click <strong>“Save”</strong>.</p>
<h3 class="ui header">Profile picture</h3>
<p>If the account does not have a picture yet, the card says <strong>“No photo”</strong>. With <strong>“Change image”</strong> you choose one from your computer.</p>
<h3 class="ui header">Sessions</h3>
<p>The <strong>Sessions</strong> tab only appears if you can close that account's sessions. At the top is <strong>“Close all their sessions”</strong>: it signs the person out of all their devices at once, and they will have to sign in again on each one. It asks you to confirm.</p>
<p>Below, the table of their open sessions, with pagination and a search by browser or IP: <strong>Browser</strong>, <strong>IP</strong>, <strong>Start</strong>, <strong>Last activity</strong>, <strong>Expires</strong> and <strong>Actions</strong>. In each row:</p>
<ul>
<li>the red button, <strong>“Force sign-out”</strong>, closes that session once you confirm it; if the session is yours, the button says <strong>“Sign out”</strong>;</li>
<li><strong>“Extend”</strong> (the calendar button, next to the red one) extends its expiry. It only appears if your user type can
  do so on that account.</li>
</ul>
<p>It is the same table as <strong>Logs › Open sessions</strong>, filtered by this person.</p>
<?php endif; ?>
<?php if (\MySpace\Controllers\MySpaceController::manualSectionVisible(['users-change-type-form'])): ?>
<h2 class="ui header" id="change-a-user-s-type">Change a user's type</h2>
<p>Only the superadministrator (root) can do it. In <strong>“Edit user”</strong>, press <strong>“Change type”</strong>. The button does not appear on your own account or on the system user.</p>
<ol>
<li><strong>Choose the new type.</strong> The screen shows the person's current type and a card for each type they can move to, with <strong>“Change to …”</strong>.</li>
<li><strong>Check the form.</strong> The form of the new type opens with the person's data. <strong>Only the type and, if the new type has one, the “Base organization” are saved</strong>; everything else is edited in “Edit user”.</li>
<li><strong>Press “Save” and confirm.</strong> Before saving it warns you that all of the person's sessions will be closed. When it finishes, you go back to their edit screen.</li>
</ol>
<p>Changing the type closes all their sessions, keeps a copy of their previous data and, with logging on, is recorded in the activity log. The type cannot be changed:</p>
<ul>
<li>for the only active superadministrator: first give that type to another account;</li>
<li>for the person in charge of an organization: the message names their organizations; assign another person in charge first.</li>
</ul>
<?php endif; ?>
