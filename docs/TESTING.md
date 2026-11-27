# Acceptance test procedure

Run on a test instance, never first on production. Record the result of each step (Pass / Fail) and keep the
REDCap and PHP error logs at hand.

## 0. Prerequisites

* A test project with at least:
  * 3 records, in 2 Data Access Groups, record ids of the form `DAG_NUMP`;
  * a project title containing spaces and an accent (for example `Étude test export`);
  * at least one record with data in several instruments.
* An API token for this project, owned by a project admin not restricted to a DAG.
* Three accounts: **A** (Project Design rights), **B** (Project Design rights, different account), **C** (no Design rights).
* A mailbox for the recipient address, and a storage directory outside the web root writable by PHP.

## 1. Installation and configuration

| # | Step | Expected result | Result |
|---|---|---|---|
| 1.1 | Enable the module, enable it on the project | Module listed on the project, link *Export record PDFs* visible | |
| 1.2 | Open the module page with no API token configured | Warning about the missing token, **Start export** disabled | |
| 1.3 | Configure token, recipient e-mail, storage path | Settings saved | |

## 2. Access control

| # | Step | Expected result | Result |
|---|---|---|---|
| 2.1 | Open the module page as **C** | Access denied message | |
| 2.2 | Call `ajax.php?action=start` as **C** (POST) | Error "You are not allowed" | |

## 3. Nominal export (account A)

| # | Step | Expected result | Result |
|---|---|---|---|
| 3.1 | Click **Start export** | Progress bar advances to 100 % | |
| 3.2 | Wait for the end | Message "Done", notification e-mail reported as sent, **Start export** disabled, token warning shown | |
| 3.3 | Check the API token setting | Token erased | |
| 3.4 | Check the notification mailbox | E-mail received, **no attachment**, correct project title and counts | |
| 3.5 | Click **Download ZIP**, open it | One PDF per record, no `FAILED_RECORDS.txt` | |
| 3.6 | Check file names | `Etude_test_export_<record_id>.pdf` (no accent, underscores, record id intact) | |
| 3.7 | Open PDFs | All instruments with data present, matching the record | |
| 3.8 | Compare PDF count with the number of records (all DAGs) | Equal | |

## 4. Persistence of the buttons

| # | Step | Expected result | Result |
|---|---|---|---|
| 4.1 | After 3.2, open another REDCap page, then come back | ZIP still listed with Download ZIP and Delete, with creation and expiry dates | |
| 4.2 | Log out and log in again as A | ZIP still listed | |

## 5. Isolation between users

| # | Step | Expected result | Result |
|---|---|---|---|
| 5.1 | As **B**, open the module page | A's ZIP is **not** listed | |
| 5.2 | As **B**, open the download URL of A's ZIP (copy it from A's browser) | Error "Unknown job", no file | |
| 5.3 | As **B**, call the delete action with A's job id | Error "Unknown job", ZIP still present for A | |
| 5.4 | On the server, check permissions of the storage directory and job directory | `0700`, owned by the PHP user; not under the web root | |
| 5.5 | On the server, check the job directory content | Only `state.json` and the ZIP (no loose PDFs) | |

## 6. Deletion and expiry

| # | Step | Expected result | Result |
|---|---|---|---|
| 6.1 | Click **Delete** and confirm | Entry disappears, directory removed on the server | |
| 6.2 | Run a second export (re-enter token), leave it | ZIP listed | |
| 6.3 | Temporarily lower `JOB_TTL` (for example 120 s) and wait for the next cron run | ZIP and directory removed; list empty | |
| 6.4 | Run another export, then disable the module on the project (without downloading) | Directory removed from the server (confirm the hook runs before settings are removed) | |

## 7. Error handling

| # | Step | Expected result | Result |
|---|---|---|---|
| 7.1 | Configure an invalid token, start | Clear error message, no job left on disk | |
| 7.2 | Use a token of a user restricted to one DAG | Only that DAG's records are exported (document the behaviour) | |
| 7.3 | Make the storage path unwritable | Error message about the storage directory | |
| 7.4 | Remove the recipient e-mail after starting (or use an unreachable SMTP) | Export completes, message says the e-mail could not be sent, ZIP downloadable | |
| 7.5 | Close the page during an export | Export stops; a new export can be started; the old one is purged after 24 h | |

## 8. Volume and robustness

| # | Step | Expected result | Result |
|---|---|---|---|
| 8.1 | Project with several hundred records | Export completes, no PHP time-out, progress bar consistent | |
| 8.2 | Project with a record id containing special characters | File name sanitized, no path traversal, export completes | |
| 8.3 | Longitudinal or repeating-instrument project | One PDF per record, content as given by the API | |

## 9. Sign-off

| Tested by | Date | REDCap version | PHP version | Overall result |
|---|---|---|---|---|
| | | | | |
