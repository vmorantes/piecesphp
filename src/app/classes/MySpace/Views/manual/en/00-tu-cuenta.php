<?php
//Generado por bin/manual: se edita el .md (src/app/manual/framework/en/00-tu-cuenta.md).
defined("BASEPATH") or die("<h1>El script no puede ser accedido directamente</h1>");
?>
<p>This manual explains the screens you can use with your account. You only see the chapters for what you are allowed to
do: if your account type changes, the manual changes with it. The same applies inside each screen: if an action named in
the manual does not appear for you, your user type does not have it.</p>
<div class="ui styled fluid accordion" data-section-accordion>
<h2 class="active title" id="logging-in-and-out"><span role="button" tabindex="0" aria-expanded="true" aria-controls="logging-in-and-out-contenido"><i class="dropdown icon" aria-hidden="true"></i>Logging in and out</span></h2>
<div class="active content" id="logging-in-and-out-contenido">
<ol>
<li>On the login screen, choose how to log in:<ul>
<li><strong>“Password”</strong>: type your username or email and your password, then click <strong>“Log in”</strong>.</li>
<li><strong>“Access code”</strong>: type your username or email and click <strong>“Send code”</strong>. A six-digit code arrives by email; type
  it (or paste it whole) into the six boxes and click <strong>“Verify and log in”</strong>. The code expires after a few minutes
  (the screen says how many); if it did not arrive, wait for <strong>“Resend code”</strong> to become active.</li>
</ul>
</li>
<li>If your account has two-step verification, it then asks for the code from your app.</li>
<li>If something fails, the message appears inside the form and the field with the problem is highlighted: fix it and
   try again.</li>
<li>To log out, open your name menu, at the top right, and choose <strong>“Logout”</strong>.</li>
</ol>
<p><img class="ui image" alt="Logging in and out" src="<?= escape_html(\MySpace\MySpaceRoutes::staticRoute('manual/es/users-form-login.webp')); ?>"></p>
<div class="ui positive message">
<div class="header">If you cannot log in</div>
<p>On the login screen, the help link lets you recover your password or username, or report another problem.</p>
</div>
</div>
<h2 class="title" id="your-preferences"><span role="button" tabindex="0" aria-expanded="false" aria-controls="your-preferences-contenido"><i class="dropdown icon" aria-hidden="true"></i>Your preferences</span></h2>
<div class="content" id="your-preferences-contenido">
<p>In the menu under your name, at the top right, <strong>“Preferences”</strong> takes you to the <strong>“Preferences”</strong> tab of <strong>“My
account”</strong>: how you see the panel. It has two cards and, below them, a <strong>“Preview”</strong> with sample text, buttons and
labels that change at once with what you choose:</p>
<ul>
<li><strong>Appearance</strong>:</li>
<li><strong>Color mode</strong>: <strong>“Light”</strong>, <strong>“Dark”</strong> or <strong>“System”</strong> (your device's). You also have it in the menu under your
    name, under <strong>“Color mode”</strong>, to change it quickly.</li>
<li><strong>Text size</strong>: <strong>“Normal”</strong>, <strong>“Large”</strong> or <strong>“Larger”</strong>.</li>
<li><strong>Text spacing</strong>: <strong>“Normal”</strong> or <strong>“Wide”</strong>, with more space between lines, paragraphs, words and letters.</li>
<li><strong>Font</strong>: <strong>“Atkinson Hyperlegible Next”</strong>, <strong>“Red Hat Text”</strong>, <strong>“IBM Plex Sans”</strong> or <strong>“Onest”</strong>, the typeface you read the panel in. With <strong>“Like the site”</strong> you get the one chosen by whoever manages the site.</li>
<li><strong>Reading and motion</strong>:</li>
<li><strong>Contrast</strong>: <strong>“Automatic”</strong> (it follows your device) or <strong>“More contrast”</strong>, with stronger text and colors.</li>
<li><strong>Motion</strong>: <strong>“Automatic”</strong> (it follows your device) or <strong>“Reduce motion”</strong>, with fewer animations.</li>
<li><strong>Transparency</strong>: <strong>“Like the system”</strong> (it follows your device, if reducing transparency is turned on there) or
    <strong>“Reduce”</strong>, with solid backgrounds instead of translucent ones.</li>
<li><strong>Focus indicator</strong>: <strong>“Normal”</strong> or <strong>“Strong”</strong>, with a more visible outline on what you have selected when you
    move with the keyboard.</li>
</ul>
<p><img class="ui image" alt="Preferences" src="<?= escape_html(\MySpace\MySpaceRoutes::staticRoute('manual/es/users-form-profile-preferencias.webp')); ?>"></p>
<p>Everything applies at once, only for you, and is saved in your account. Each group also has <strong>“Like the site”</strong>, which
follows whatever the administrator chose and says below what that is (for example, “Like the site: More contrast”). It
is what you have until you choose something else, and choosing it undoes your choice.</p>
</div>
<h2 class="title" id="the-search-box"><span role="button" tabindex="0" aria-expanded="false" aria-controls="the-search-box-contenido"><i class="dropdown icon" aria-hidden="true"></i>The search box</span></h2>
<div class="content" id="the-search-box-contenido">
<p>In the top bar, <strong>“Search features…”</strong> (or <strong>Ctrl K</strong>) searches what you can open: the module screens, the
configuration, your account and, under <strong>“Manual”</strong>, the chapters and sections of this manual that apply to you. Type
part of the name; it ignores case and accents. If nothing matches, it says <strong>“No results”</strong>.</p>
</div>
<h2 class="title" id="help"><span role="button" tabindex="0" aria-expanded="false" aria-controls="help-contenido"><i class="dropdown icon" aria-hidden="true"></i>Help</span></h2>
<div class="content" id="help-contenido">
<p>The question mark icon in the top bar opens the <strong>help center</strong>: this manual and, if your organization has it
configured, the form to <strong>contact support</strong>.</p>
</div>
<h2 class="title" id="the-assistant"><span role="button" tabindex="0" aria-expanded="false" aria-controls="the-assistant-contenido"><i class="dropdown icon" aria-hidden="true"></i>The assistant</span></h2>
<div class="content" id="the-assistant-contenido">
<p>If the administrator has turned it on for you, you have the <strong>assistant</strong> button in the top bar. On a
phone it is in the menu under your name. It opens a window where you ask in plain language about the platform: where
something is done (“Where do I create a new user?”), where this manual explains it (“Where is the manual for
publications?”) or what you have pending (“Do I have unread notifications?”).</p>
<ul>
<li>It answers <strong>only with what you can see</strong> on the platform, and below the answer it leaves buttons to go to the screens
  it names.</li>
<li><strong>It only handles the platform.</strong> If you ask it something else, it says it cannot and offers what it can do.</li>
<li><strong>Enter</strong> sends; <strong>Shift+Enter</strong> adds a line break. Each question, at most 1,000 characters.</li>
<li><strong>The conversation is kept</strong> even if you change screen or close the browser, on that same computer and only for you.
  It is erased on its own after a while without using the chat (one hour, unless the administrator sets another time),
  when you log out, and with <strong>“New conversation”</strong>, at the top of the window. <strong>Esc</strong> or the <strong>×</strong> close it without
  erasing it.</li>
<li>If the assistant reached its usage limit, the window tells you so: when it renews or, if the limit does not renew on its
  own, that the administrator can reset it. If it is not available to you, the button does not appear.</li>
</ul>
</div>
</div>
