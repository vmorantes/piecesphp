---
titulo: Site design
rutas: [site-design-view]
---

# Site design

This is where the design of the public site delivered by the designer is published. All of it is checked before it is published: if something
fails, the site stays as it is and the screen says what failed and how to fix it. To get there, use the gear button in the top bar,
**“System settings” › “System” › “Site design”**. Only the main user sees it.

![Site design](img/site-design-view.webp)

## Publishing a design

1. In **“Publish a design”**, press **“Choose zip”** and choose the designer's file. The maximum size is shown below.
2. If the new design no longer brings some page of the site and that is what you want, turn on **“Also remove the pages that no longer come”**.
   When off, a zip that lacks a page is rejected.
3. Press **“Publish”**. The zip stays **“In the queue”** and is published in about a minute. The screen updates by itself.

Whoever maintains the server can also turn on SFTP access: a folder for the designer, outside the website, for the zip or the files of their
`site/` folder as they are. If there is one, the screen names it. It is picked up after one minute without changes, and the result appears on
this screen and in a text file inside the same folder. If all they
upload is something else, such as the whole `site/` folder, it is not picked up, and after a minute this screen and an `_AVISO.txt` file in their
folder say so. Whatever they leave next to a zip or to their pages is not reported. Pages cannot be removed that way: that is done from the panel.

!!! warning "Take what was published to the project repository"
    The next deployment will put in place the design found in the repository. Press **“Download”** in that notice and hand the zip to
    whoever maintains the project: it downloads the design in place right now. If that is not any version in the history, the notice says so and
    offers no download.

## The history

**“History”** lists every design that arrived, with its date, where it came from and who uploaded it:

| Status | What it means |
| --- | --- |
| Published | The site changed. **“What changed”** lists the files. |
| Rejected | The site stays as it was. **“What failed and how to fix it”** explains it; correct it and upload it again. |
| No changes | What arrived was the same as what is published. |
| Published now | It is the design the site has right now. If no entry carries it, the site changed some other way: a deployment or an import. |

- **“Download”** gets the zip of that entry.
- **“Go back to this version”** publishes that design again, with the same checks. The pages that were not in it are removed,
  and the history says which version it went back to, with its date. The last five
  are kept, and also the site as it was before the first publication. What the project provides, rather than the designer, stays as it is today.

When a design is published or rejected, the main user sees an alert in the panel until this screen is opened.

## If it is not published

| What the screen says | What to do |
| --- | --- |
| The server task is not running | Copy the line shown and ask whoever maintains the server to add it to the task scheduler. If it is already there, give them the command below it: it says why it does not publish. It is normal to see this right after turning it on. |
| The designer folder is not valid | Pass the text on to whoever maintains the server. What you upload from the panel is still published. |
| What the task reported in its last run | Pass the text on to whoever maintains the server: there is something the task could not do. It goes away by itself once it is fixed. |
| The panel cannot receive designs | Pass on the text shown below it to whoever maintains the server: it says what is missing. |
| Este paquete es de otro sitio (This package is from another site) | The zip of another project was uploaded. If it really is the design of this one, ask the designer to return only the `site/` folder (and `DESIGN.md`). |
| There is no active public site yet | The first site is set up by whoever maintains the project, from the terminal. |
