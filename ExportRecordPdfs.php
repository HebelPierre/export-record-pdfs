<?php
/**
 * Export Record PDFs - REDCap External Module
 *
 * Generates one PDF per record through the REDCap API ("pdf" content), zips them
 * and keeps the ZIP in a private directory reachable only by the initiating user.
 *
 * Processing is done in small batches driven by the browser (see index.php) so that
 * large projects do not hit PHP/web-server time limits.
 *
 * @license MIT (see LICENSE)
 * @author  Pierre HEBEL, CHU de Nice
 *
 * Job life cycle:  startJob() -> processBatch() x N -> finishJob() -> download -> deleteJob()
 */

namespace CHUNice\ExportRecordPdfs;

use ExternalModules\AbstractExternalModule;

class ExportRecordPdfs extends AbstractExternalModule
{
    /** Number of records converted per AJAX call. */
    const BATCH_SIZE = 5;

    /** Jobs older than this many seconds are purged automatically. */
    const JOB_TTL = 86400;

    // ------------------------------------------------------------------
    // Access control
    // ------------------------------------------------------------------

    /** Only super users and users with Project Design rights may run an export. */
    public function userMayExport(): bool
    {
        $user = $this->getUser();
        return $user->isSuperUser() || $user->hasDesignRights();
    }

    // ------------------------------------------------------------------
    // Job life cycle
    // ------------------------------------------------------------------

    /**
     * Creates a job: reads project info and the record list, prepares the private directory.
     *
     * @return array Job id and number of records to process
     */
    public function startJob(): array
    {
        $this->assertAllowed();
        $this->purgeExpiredJobs();

        if (!$this->getProjectSetting('api-token')) {
            throw new \Exception('No API token configured in the module settings.');
        }

        // Project title (used to build file names)
        $project = json_decode($this->apiCall(['content' => 'project', 'format' => 'json', 'returnFormat' => 'json']), true);
        $title   = $project['project_title'] ?? ('project_' . $this->getProjectId());

        // Record ids: ask only for the record id field, then de-duplicate
        // (longitudinal / repeating projects return several rows per record).
        $idField = \REDCap::getRecordIdField();
        $rows = json_decode($this->apiCall([
            'content' => 'record', 'format' => 'json', 'type' => 'flat',
            'fields' => [$idField], 'returnFormat' => 'json'
        ]), true);
        if (!is_array($rows) || isset($rows['error'])) {
            throw new \Exception('Could not read the record list: ' . json_encode($rows));
        }
        $records = array_values(array_unique(array_column($rows, $idField)));
        if (!$records) {
            throw new \Exception('The project has no record.');
        }

        // Private working directory, unguessable name, owner-only permissions
        $jobId = $this->createJobDir();

        $state = [
            'owner'    => $this->getUser()->getUsername(),
            'pid'      => (int)$this->getProjectId(),
            'created'  => time(),
            'title'    => $this->sanitize($title),
            'records'  => $records,
            'next'     => 0,
            'failed'   => [],
            'zip'      => null,
            'finished' => false,
        ];
        $this->saveState($jobId, $state);

        return ['job' => $jobId, 'total' => count($records)];
    }

    /**
     * Lists the finished exports (ZIP still on disk) of the current user for the current project.
     * Lets the UI offer "Download" / "Delete" again after the user left and came back to the page.
     */
    public function listJobs(): array
    {
        $this->assertAllowed();
        $jobs = [];
        foreach (glob($this->baseDir() . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $id = basename($dir);
            if (!preg_match('/^[a-f0-9]{32}$/', $id)) {
                continue;
            }
            $s = $this->readState($dir);
            if (!$s || empty($s['finished'])
                || $s['owner'] !== $this->getUser()->getUsername()
                || $s['pid'] !== (int)$this->getProjectId()
                || !is_file($dir . '/' . $s['zip'])) {
                continue;
            }
            $jobs[] = [
                'job'     => $id,
                'zip'     => $s['zip'],
                'size'    => filesize($dir . '/' . $s['zip']),
                'created' => $s['created'],
                'expires' => $s['created'] + self::JOB_TTL,
                'failed'  => count($s['failed']),
            ];
        }
        usort($jobs, function ($a, $b) { return $b['created'] <=> $a['created']; });
        return $jobs;
    }

    /** Converts the next batch of records to PDF files. */
    public function processBatch(string $jobId): array
    {
        $state = $this->loadState($jobId);
        $dir   = $this->jobDir($jobId);
        $end   = min($state['next'] + self::BATCH_SIZE, count($state['records']));

        for ($i = $state['next']; $i < $end; $i++) {
            $record = $state['records'][$i];
            try {
                $pdf = $this->apiCall([
                    'content' => 'pdf', 'record' => $record,
                    'compactDisplay' => 'false', 'returnFormat' => 'json'
                ]);
                // A valid PDF starts with "%PDF"; anything else is an API error message.
                if (strncmp($pdf, '%PDF', 4) !== 0) {
                    throw new \Exception(substr($pdf, 0, 200));
                }
                // Naming: <project_title>_<record id>.pdf  (record id = DAG_NUMP)
                file_put_contents($dir . '/' . $state['title'] . '_' . $this->sanitize($record) . '.pdf', $pdf);
            } catch (\Exception $e) {
                $state['failed'][] = $record;
            }
        }
        $state['next'] = $end;
        $this->saveState($jobId, $state);

        return ['done' => $end, 'total' => count($state['records']), 'failed' => count($state['failed'])];
    }

    /** Zips the PDFs, removes them, sends a notification e-mail (no attachment), erases the API token. */
    public function finishJob(string $jobId): array
    {
        $state = $this->loadState($jobId);
        $dir   = $this->jobDir($jobId);

        $zipName = $state['title'] . '_PDF_export.zip';
        $zipPath = $dir . '/' . $zipName;
        $zip = new \ZipArchive();
        if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \Exception('Cannot create the ZIP file.');
        }
        $pdfs = glob($dir . '/*.pdf');
        foreach ($pdfs as $pdf) {
            $zip->addFile($pdf, basename($pdf));
        }
        if ($state['failed']) {
            $zip->addFromString('FAILED_RECORDS.txt', implode("\n", $state['failed']));
        }
        $zip->close();
        foreach ($pdfs as $pdf) {
            unlink($pdf); // keep only the ZIP on disk
        }

        $state['zip'] = $zipName;
        $state['finished'] = true;
        $this->saveState($jobId, $state);

        $mailed = $this->notify($state);

        // The token is only needed for the export: do not leave it in the database.
        $this->removeProjectSetting('api-token');

        return ['zip' => $zipName, 'size' => filesize($zipPath), 'failed' => $state['failed'], 'mailed' => $mailed];
    }

    /** Streams the ZIP to the browser (owner and project are checked by loadState()). */
    public function download(string $jobId): void
    {
        $state = $this->loadState($jobId);
        if (empty($state['finished'])) {
            throw new \Exception('Export not finished.');
        }
        // getSafePath() guarantees the ZIP lives inside the job directory
        $path = $this->getSafePath($state['zip'], $this->jobDir($jobId));
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $state['zip'] . '"');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, no-store');
        readfile($path);
    }

    /** Deletes a job and everything it contains. */
    public function deleteJob(string $jobId): void
    {
        $this->loadState($jobId); // ownership check
        $this->rrmdir($this->jobDir($jobId));
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Sends a notification e-mail only. The ZIP is deliberately never attached or
     * sent (size and security): it stays in the private storage and can only be
     * downloaded from REDCap by the user who launched the export.
     */
    private function notify(array $state): bool
    {
        $to = $this->getProjectSetting('recipient-email');
        if (!$to) {
            return false;
        }
        $from = $this->getUser()->getEmail() ?: $GLOBALS['project_contact_email'];

        $body = '<p>The PDF export of project "' . htmlspecialchars($state['title']) . '" is complete ('
              . count($state['records']) . ' records, ' . count($state['failed']) . ' failure(s)).</p>'
              . '<p>The ZIP file is available for download in REDCap, from the module page, '
              . 'to the user who launched the export only.</p>';

        return (bool)\REDCap::email($to, $from, 'REDCap PDF export: ' . $state['title'], $body);
    }

    /** Calls the REDCap API with the project token. Returns the raw response body. */
    private function apiCall(array $params): string
    {
        $params['token'] = $this->getProjectSetting('api-token');
        $url = $this->getProjectSetting('api-url') ?: (APP_PATH_WEBROOT_FULL . 'api/');

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($params, '', '&'),
            CURLOPT_SSL_VERIFYPEER => true,   // the legacy script disabled this; keep it on
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_TIMEOUT        => 300,
        ]);
        $out  = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        // No curl_close(): it has had no effect since PHP 8.0 and is deprecated in PHP 8.5.
        // The handle is released when it goes out of scope (also true on PHP 7.4).
        unset($ch);

        if ($out === false || $code !== 200) {
            throw new \Exception("API call failed (HTTP $code) $err " . (is_string($out) ? substr($out, 0, 200) : ''));
        }
        return $out;
    }

    /** ASCII-only file name part: accents transliterated, spaces -> "_", other symbols dropped. */
    private function sanitize(string $s): string
    {
        $s = trim(str_replace(' ', '_', $s));
        $t = @iconv('UTF-8', 'ASCII//TRANSLIT', $s);
        $s = preg_replace('/[^A-Za-z0-9_\-]/', '', $t !== false ? $t : $s);
        return $s !== '' ? $s : 'x';
    }

    private function assertAllowed(): void
    {
        if (!$this->userMayExport()) {
            throw new \Exception('You are not allowed to run this export.');
        }
    }

    private function baseDir(?int $pid = null): string
    {
        $base = $this->getProjectSetting('storage-path', $pid) ?: (sys_get_temp_dir() . '/redcap_em_pdf_export');
        if (!is_dir($base)) {
            mkdir($base, 0700, true);
        }
        return rtrim($base, '/\\');
    }

    /**
     * Creates a new private job directory and returns the generated job id.
     * The id is random (never derived from user input), the directory is owner-only (0700).
     */
    private function createJobDir(): string
    {
        $jobId = bin2hex(random_bytes(16));
        if (!mkdir($this->baseDir() . '/' . $jobId, 0700, true)) {
            throw new \Exception('Cannot create the storage directory (check the storage path setting).');
        }
        return $jobId;
    }

    /**
     * Returns the directory of an EXISTING job. The job id comes from the browser, so the path is
     * validated twice: strict id format, then getSafePath() (path traversal protection: the result
     * must be inside the storage directory). Any failure is reported as an unknown job, without
     * leaking server paths.
     */
    private function jobDir(string $jobId): string
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $jobId)) {
            throw new \Exception('Invalid job id.');
        }
        try {
            return $this->getSafePath($jobId, $this->baseDir());
        } catch (\Throwable $e) {
            throw new \Exception('Unknown job.');
        }
    }

    private function saveState(string $jobId, array $state): void
    {
        file_put_contents($this->jobDir($jobId) . '/state.json', json_encode($state), LOCK_EX);
    }

    /** Reads state.json of a job directory (null if missing/corrupt). */
    private function readState(string $dir): ?array
    {
        $file = $dir . '/state.json';
        $s = is_file($file) ? json_decode(file_get_contents($file), true) : null;
        return is_array($s) ? $s : null;
    }

    /** Loads job state and enforces: same user, same project. */
    private function loadState(string $jobId): array
    {
        $this->assertAllowed();
        $state = $this->readState($this->jobDir($jobId));
        if (!$state || $state['owner'] !== $this->getUser()->getUsername() || $state['pid'] !== (int)$this->getProjectId()) {
            throw new \Exception('Unknown job.');
        }
        return $state;
    }

    /**
     * Deletes job directories older than JOB_TTL (age = creation time stored in state.json).
     * With $force, deletes ALL jobs of the given project regardless of age.
     *
     * @return int number of deleted jobs
     */
    private function purgeExpiredJobs(?int $pid = null, bool $force = false): int
    {
        $n = 0;
        foreach (glob($this->baseDir($pid) . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (!preg_match('/^[a-f0-9]{32}$/', basename($dir))) {
                continue; // never touch directories we did not create
            }
            $s = $this->readState($dir);
            $created = $s['created'] ?? filemtime($dir);
            $mine = $force && $s && (int)$s['pid'] === (int)$pid;
            if ($mine || $created < time() - self::JOB_TTL) {
                $this->rrmdir($dir);
                $n++;
            }
        }
        return $n;
    }

    // ------------------------------------------------------------------
    // Automatic clean-up (cron + disable hook)
    // ------------------------------------------------------------------

    /** Cron entry point (see config.json): purges expired exports of every project using the module. */
    public function purgeCron(): string
    {
        $n = 0;
        foreach ($this->getProjectsWithModuleEnabled() as $pid) {
            $n += $this->purgeExpiredJobs((int)$pid);
        }
        return "Purged $n expired export(s).";
    }

    /** When the module is disabled on a project, nothing could purge its exports later: delete them now. */
    public function redcap_module_project_disable($version, $project_id)
    {
        $this->purgeExpiredJobs((int)$project_id, true);
    }

    private function rrmdir(string $dir): void
    {
        foreach (glob($dir . '/*') ?: [] as $f) {
            is_dir($f) ? $this->rrmdir($f) : unlink($f);
        }
        @rmdir($dir);
    }
}
