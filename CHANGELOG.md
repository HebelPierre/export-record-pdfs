# Changelog

## 0.1.0

First release.

* One PDF per record through the REDCap API, processed in browser-driven batches.
* ZIP kept in a private directory; download and deletion restricted to the initiating user.
* Finished exports stay listed (Download / Delete) when the user leaves and returns to the module page.
* Exports purged after 24 h (hourly cron), on manual deletion, and when the module is disabled on the project.
* Notification e-mail only (the ZIP is never e-mailed).
* API token erased from the module settings after a successful export.
