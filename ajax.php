<?php
/**
 * AJAX endpoint of the Export Record PDFs module.
 * Authentication and CSRF protection are provided by the External Module framework;
 * per-job ownership checks are done in ExportRecordPdfs::loadState().
 */

$action = $_GET['action'] ?? ($_POST['action'] ?? '');
$job    = $_POST['job'] ?? ($_GET['job'] ?? '');

try {
    if ($action === 'download') {
        $module->download($job);   // streams the ZIP, no JSON
        exit;
    }
    header('Content-Type: application/json');
    switch ($action) {
        case 'list':   $res = $module->listJobs(); break;
        case 'start':  $res = $module->startJob(); break;
        case 'batch':  $res = $module->processBatch($job); break;
        case 'finish': $res = $module->finishJob($job); break;
        case 'delete': $module->deleteJob($job); $res = ['deleted' => true]; break;
        default: throw new \Exception('Unknown action.');
    }
    echo json_encode($res);
} catch (\Throwable $e) {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['error' => $e->getMessage()]);
}
