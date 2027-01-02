<?php
//Generado por bin/manual: se edita el .md (src/app/manual/framework/en/44-suscriptores.md).
defined("BASEPATH") or die("<h1>El script no puede ser accedido directamente</h1>");
?>
<p>Everyone who writes through the contact form or subscribes is kept here. Anyone who did not accept communications shows “No”: do not send them newsletters.</p>
<?php if (\MySpace\Controllers\MySpaceController::manualSectionVisible(['newsletter-admin-list'])): ?>
<h2 class="ui header" id="the-contacts-list">The contacts list</h2>
<p>How to get there: <strong>“Contacts”</strong>, in the side menu.</p>
<p><img class="ui image" alt="The contacts list" src="<?= escape_html(\MySpace\MySpaceRoutes::staticRoute('manual/es/newsletter-admin-list.webp')); ?>"></p>
<p>The table shows: <strong>#</strong>, <strong>Name</strong>, <strong>Email</strong>, <strong>Accepts communications</strong> and <strong>Actions</strong>. In each row you can <strong>“Edit”</strong> or <strong>“Delete”</strong>.</p>
<p>At the top are <strong>“Add contact”</strong> and <strong>“Export current list”</strong>.</p>
<?php endif; ?>
<?php if (\MySpace\Controllers\MySpaceController::manualSectionVisible(['newsletter-admin-forms-add', 'newsletter-admin-forms-edit'])): ?>
<h2 class="ui header" id="add-and-edit-a-contact">Add and edit a contact</h2>
<p>How to get there: click <strong>“Add contact”</strong>, or <strong>“Edit”</strong> in a contact's row.</p>
<p><img class="ui image" alt="Add and edit a contact" src="<?= escape_html(\MySpace\MySpaceRoutes::staticRoute('manual/es/newsletter-admin-forms-add.webp')); ?>"></p>
<table class="ui celled table">
<thead>
<tr>
<th>Field</th>
<th>Required</th>
<th>What it is for</th>
</tr>
</thead>
<tbody>
<tr>
<td>Name</td>
<td>Yes</td>
<td>The contact's name.</td>
</tr>
<tr>
<td>Email</td>
<td>Yes</td>
<td>Their email address.</td>
</tr>
<tr>
<td>Accepts communications</td>
<td>No</td>
<td>Tick it if the person agrees to receive communications.</td>
</tr>
</tbody>
</table>
<p>When editing, the <strong>“Consent history”</strong> is below: one line per change, the most recent first, with its date, <strong>“Yes”</strong> or <strong>“No”</strong> and where it came from (<strong>“Contact form”</strong>, <strong>“Panel”</strong> or <strong>“Subscription”</strong>). It keeps the last 20 changes. A contact from before this history starts empty, with “No changes recorded yet.”, and fills in with its next change.</p>
<p>If someone who already accepted writes again without ticking the box, they stay on “Yes”: leaving it empty is not asking to be removed. To unsubscribe a person, edit their contact and untick it. If you unsubscribe someone here, they can only be signed up again from here: neither the contact form nor the subscription changes it. If the person asks you to, edit their contact and tick the box. The same goes for a contact on “No” with no changes in their history: it dates from before the history was kept.</p>
<p>Buttons: <strong>“Save”</strong> and, when editing, <strong>“Delete”</strong>.</p>
<?php endif; ?>
