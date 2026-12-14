# Newsletters plugin

Weekly parish newsletters for WordPress, built for St Patrick's (one newsletter) and ManxCatholic (three).

- **Newsletters > Add newsletter**: one form. Pick the Sunday, and the title is suggested from the liturgical
  calendar (England & Wales). Drop in the file for each newsletter: Word files (doc, docx, odt, rtf) are turned
  into PDFs on upload, and only the PDF goes on the website. The photo comes from the season's photos (set in
  Settings), last week's, or one picked for the feast. Publish now, schedule for Saturday morning, or save a draft.
- **The newsletter page** shows the PDF with pdf.js (bundled in `assets/pdfjs`). On phones a folded A4 leaflet is
  split into its pages in reading order, so nobody has to pinch and zoom. Works on classic themes (e.g. Hestia)
  and block themes.
- **The list page**: put the Newsletters list block on a page and choose it in Settings. Newsletters are grouped
  by month.
- **Tidy up old ones**: turns newsletters posted the old way (a File block and a date tag) into ones this plugin
  shows, converting any Word files. It lists what it will do first, then works ten at a time.

Converting Word files needs LibreOffice in the PHP container. `ghcr.io/yingatech/php-fpm` includes it from
YingaTech/docker#6. Without it the form asks for a PDF instead.

## Tests

`php tests/liturgy-test.php` checks the Sunday names against the Missal and past newsletters. It runs in the
Release workflow too.

## Releases and updates

Every merge to `main` that changes `yinga-newsletters/` is released automatically. The Release workflow gives it
the release date as its version (`2026.12.14`, then `2026.12.14.2` for a second release that day), writes that
into `yinga-newsletters/yinga-newsletters.php` in the zip, lints, runs the tests, and publishes a GitHub release
with `yinga-newsletters.zip`, `yinga-newsletters.json` and notes from the commit messages since the last release.

Sites check `releases/latest/download/yinga-newsletters.json` about twice a day and update themselves (automatic
updates start on; an admin can turn them off). So `main` is what every site runs: try a change by hand from its
branch before merging. In git the version stays `9999.dev`, so a copy deployed from a branch never updates itself
over the top of what you're trying - nor ever again, so once you're done, install the latest release's zip
(Plugins > Add New > Upload) to put that site back on automatic updates.

Don't make or promote a release by hand: only the workflow attaches the files sites update from.
