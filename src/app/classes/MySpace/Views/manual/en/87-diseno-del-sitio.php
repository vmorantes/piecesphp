<?php
//Generado por bin/manual: se edita el .md (src/app/manual/framework/en/87-diseno-del-sitio.md).
defined("BASEPATH") or die("<h1>El script no puede ser accedido directamente</h1>");
?>
<p>This is where the design of the public site delivered by the designer is published. All of it is checked before it is published: if something
fails, the site stays as it is and the screen says what failed and how to fix it. To get there, use the gear button in the top bar,
<strong>“System settings” › “System” › “Site design”</strong>. Only the main user sees it.</p>
<p><img class="ui image" alt="Site design" src="<?= escape_html(\MySpace\MySpaceRoutes::staticRoute('manual/es/site-design-view.webp')); ?>"></p>
<h2 class="ui header" id="publishing-a-design">Publishing a design</h2>
<ol>
<li>In <strong>“Publish a design”</strong>, press <strong>“Choose zip”</strong> and choose the designer's file. The maximum size is shown below.</li>
<li>If the new design no longer brings some page of the site and that is what you want, turn on <strong>“Also remove the pages that no longer come”</strong>.
   When off, a zip that lacks a page is rejected.</li>
<li>Press <strong>“Publish”</strong>. The zip stays <strong>“In the queue”</strong> and is published in about a minute. The screen updates by itself.</li>
</ol>
<p>Whoever maintains the server can also turn on SFTP access: a folder for the designer, outside the website, for the zip or the files of their
<code>site/</code> folder as they are. If there is one, the screen names it. It is picked up after one minute without changes, and the result appears on
this screen and in a text file inside the same folder. If all they
upload is something else, such as the whole <code>site/</code> folder, it is not picked up, and after a minute this screen and an <code>_AVISO.txt</code> file in their
folder say so. Whatever they leave next to a zip or to their pages is not reported. Pages cannot be removed that way: that is done from the panel.</p>
<div class="ui warning message">
<div class="header">Take what was published to the project repository</div>
<p>The next deployment will put in place the design found in the repository. Press <strong>“Download”</strong> in that notice and hand the zip to
whoever maintains the project: it downloads the design in place right now. If that is not any version in the history, the notice says so and
offers no download.</p>
</div>
<h2 class="ui header" id="the-history">The history</h2>
<p><strong>“History”</strong> lists every design that arrived, with its date, where it came from and who uploaded it:</p>
<table class="ui celled table">
<thead>
<tr>
<th>Status</th>
<th>What it means</th>
</tr>
</thead>
<tbody>
<tr>
<td>Published</td>
<td>The site changed. <strong>“What changed”</strong> lists the files.</td>
</tr>
<tr>
<td>Rejected</td>
<td>The site stays as it was. <strong>“What failed and how to fix it”</strong> explains it; correct it and upload it again.</td>
</tr>
<tr>
<td>No changes</td>
<td>What arrived was the same as what is published.</td>
</tr>
<tr>
<td>Published now</td>
<td>It is the design the site has right now. If no entry carries it, the site changed some other way: a deployment or an import.</td>
</tr>
</tbody>
</table>
<ul>
<li><strong>“Download”</strong> gets the zip of that entry.</li>
<li><strong>“Go back to this version”</strong> publishes that design again, with the same checks. The pages that were not in it are removed,
  and the history says which version it went back to, with its date. The last five
  are kept, and also the site as it was before the first publication. What the project provides, rather than the designer, stays as it is today.</li>
</ul>
<p>When a design is published or rejected, the main user sees an alert in the panel until this screen is opened.</p>
<h2 class="ui header" id="if-it-is-not-published">If it is not published</h2>
<table class="ui celled table">
<thead>
<tr>
<th>What the screen says</th>
<th>What to do</th>
</tr>
</thead>
<tbody>
<tr>
<td>The server task is not running</td>
<td>Copy the line shown and ask whoever maintains the server to add it to the task scheduler. If it is already there, give them the command below it: it says why it does not publish. It is normal to see this right after turning it on.</td>
</tr>
<tr>
<td>The designer folder is not valid</td>
<td>Pass the text on to whoever maintains the server. What you upload from the panel is still published.</td>
</tr>
<tr>
<td>What the task reported in its last run</td>
<td>Pass the text on to whoever maintains the server: there is something the task could not do. It goes away by itself once it is fixed.</td>
</tr>
<tr>
<td>The panel cannot receive designs</td>
<td>Pass on the text shown below it to whoever maintains the server: it says what is missing.</td>
</tr>
<tr>
<td>Este paquete es de otro sitio (This package is from another site)</td>
<td>The zip of another project was uploaded. If it really is the design of this one, ask the designer to return only the <code>site/</code> folder (and <code>DESIGN.md</code>).</td>
</tr>
<tr>
<td>There is no active public site yet</td>
<td>The first site is set up by whoever maintains the project, from the terminal.</td>
</tr>
</tbody>
</table>
