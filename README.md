# Export Record PDFs

A REDCap External Module that generates **one PDF per record** (all instruments, with data) for the
current project, bundles them into a **ZIP stored privately**, and lets **only the user who launched the export**
download it. A notification e-mail is sent to a configured address.

It is designed for archiving and distribution purposes and to be **enabled temporarily** on a project:
enable it, run the export, download the ZIP, disable it.

It replaces the manual workflow of exporting the PDF of each record one by one from the REDCap interface,
and any server-side scripts that were previously needed to call the API in a loop.


## Requirements

| Item | Requirement |
|---|---|
| REDCap | 16.0.0 or later (External Module Framework version 16) |
| PHP | 7.4 or later (code checked for compatibility up to PHP 8.5) with the `curl` and `zip` (ZipArchive) extensions |
| Project | An API token for the project, owned by a user with PDF/data export rights who is **not restricted to a Data Access Group** (otherwise only part of the records is exported) |
| Users | Super users or users with *Project Design* rights can run the export |

## Installation

1. Copy the module folder, named `export_record_pdfs_v0.1.0`, into the REDCap `modules` directory
   (or install it from the REDCap Repo through the Control Center, once published).
2. In *Control Center > External Modules*, enable the module, then enable it on the target project.

## Configuration

In the project: *External Modules > Manage > Export Record PDFs > Configure*.

| Setting | Required | Description |
|---|---|---|
| API token | yes | Token of the current project. **It is erased automatically after a successful export.** |
| Recipient e-mail | yes | Receives the completion notification (never the ZIP). |
| API URL | no | Defaults to this server's API URL (`.../api/`). |
| Storage path | no | Absolute server path for private storage. Should be **outside the web root** and writable by the PHP user. Defaults to a sub-directory of the system temporary directory. |

![Settings](docs/img/settings.png)

## Usage

1. Open *Export record PDFs* in the project's left menu (External Modules section).
2. Click **Start export**. Keep the page open: records are processed in small batches driven by the browser.
3. When finished, the ZIP appears under *Available exports* with **Download ZIP** and **Delete** buttons.
   They remain available if you navigate elsewhere in REDCap and come back.
4. Download the ZIP, then delete it (or let it expire) and disable the module on the project.

![Export in progress](docs/img/progress.png)
![Available exports](docs/img/available-exports.png)

### File naming

Each PDF is named `<project_title>_<record_id>.pdf`.

* In the title, spaces become `_`, accents are transliterated and other symbols removed.
* The record id is used as is (for example `DAG_NUMP`).

Records for which the API returns an error are listed in `FAILED_RECORDS.txt` inside the ZIP.

## Security model

* Only super users and users with Project Design rights can use the page and its actions.
* Every export has an unguessable id and its own directory (`0700`). The owner and project are stored with it and
  re-checked on every action, so another user cannot download or delete it, even by guessing the URL.
* The ZIP is only served by the module (authenticated). Keep the storage path outside the web root so that it
  cannot be requested directly.
* TLS certificate verification is enabled for API calls.
* The API token is stored in clear text in the module settings while configured, and removed after a successful export.
  Revoke the token once you are done.
* The ZIP is never sent by e-mail; only a notification is.

### Automatic clean-up

Stored exports are deleted:

* after 24 hours, by an hourly module cron (`purgeCron`), and opportunistically when a new export starts;
* immediately, with the **Delete** button;
* when the module is disabled on the project (**download the ZIP first**).

If the module is disabled for the whole server, nothing can purge the files any more: delete the exports first.

## Limitations

* Processing is driven by the browser: closing the page interrupts the export (it can be restarted; the unfinished one is purged after 24 h).
* Very large projects (thousands of records) take time, as one API call is made per record.
* The standard REDCap record PDF is produced; longitudinal and repeating-instrument projects follow the API defaults.
* The API token must be entered again before each new export.

## Testing

A manual acceptance procedure is provided in [docs/TESTING.md](docs/TESTING.md).

## Support and contributions

Issues and pull requests are welcome on the module's repository. See [CHANGELOG.md](CHANGELOG.md) for release notes.

## License

[MIT](LICENSE) - Copyright (c) 2026 Pierre HEBEL, CHU de Nice.
