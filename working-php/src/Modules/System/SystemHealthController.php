<?php

namespace App\Modules\System;

use App\Common\Database\Database;
use App\Modules\Integrity\DigitalSignatureService;
use App\Modules\Integrity\HashChainService;

class SystemHealthController
{
    public function index()
    {
        $db = Database::getInstance();
        
        $integrityCheckResult = [
            'verified_percentage' => 'N/A',
            'last_checked' => 'Never',
            'mismatched_ids' => [],
        ];

        if (file_exists(\App\Modules\Integrity\Jobs\IntegrityCheckJob::resultPath())) {
            $integrityCheckResult = json_decode(file_get_contents(\App\Modules\Integrity\Jobs\IntegrityCheckJob::resultPath()), true);
        }

        $issues = [];

        // Seal failures sealed since the check are rechecked away (the first 100 of each, as the table shows)
        $storedEntrySealIds = array_slice($integrityCheckResult['invalid_entry_seal_ids'] ?? [], 0, 100);
        $storedChainSealCodes = array_slice($integrityCheckResult['invalid_chain_seal_tracking_codes'] ?? [], 0, 100);
        $failingEntrySealIds = \App\Modules\Integrity\SealRecheck::failingEntrySealIds($storedEntrySealIds);
        $failingChainSealCodes = \App\Modules\Integrity\SealRecheck::failingChainSealCodes($storedChainSealCodes);
        // Counted among the rechecked rows only (the first 100 of each list)
        $entrySealsSealedSinceCheck = count($storedEntrySealIds) - count($failingEntrySealIds);
        $chainSealsSealedSinceCheck = count($storedChainSealCodes) - count($failingChainSealCodes);
        $sealedSinceCheck = $entrySealsSealedSinceCheck + $chainSealsSealedSinceCheck;

        // Log entries whose hash link or signature fails, and entries whose entry seal fails
        $issues = array_merge(
            $this->logIssues($integrityCheckResult['mismatched_ids'] ?? [], 'Log Chain Corruption'),
            $this->logIssues($failingEntrySealIds, 'Invalid Entry Seal')
        );

        // Documents whose chain seal fails (status, step, holder, decline reason, released-by or chain head changed)
        $issues = array_merge($issues, $this->chainSealIssues($failingChainSealCodes));

        if (!empty($integrityCheckResult['mismatched_document_tracking_codes'])) {
            $limitedCodes = array_slice($integrityCheckResult['mismatched_document_tracking_codes'], 0, 100);
            $codes = array_map(function($c) { return "'".addslashes($c)."'"; }, $limitedCodes);
            $codesStr = implode(',', $codes);
            $stmt = $db->query("SELECT * FROM documents WHERE tracking_code IN ($codesStr)");
            $mismatchedDocuments = $stmt->fetchAll();
            
            foreach ($mismatchedDocuments as $doc) {
                $issues[] = [
                    'type' => 'Live State Tampering',
                    'tracking_code' => $doc['tracking_code'],
                    'title' => $doc['title'],
                    'description' => "Status: {$doc['status']}",
                    'log_id' => null,
                    'hash' => null,
                    'user_name' => null
                ];
            }
        }

        $page = $_GET['page'] ?? 1;
        $totalItems = count($issues);
        $paginator = new \App\Common\Utils\Paginator($totalItems, 10, $page, '?page=(:num)&' . http_build_query(array_diff_key($_GET, ['page' => ''])));
        
        $paginatedIssues = array_slice($issues, $paginator->getOffset(), $paginator->getLimit());

        $fjPage = $_GET['fj_page'] ?? 1;
        $appHealthMetrics = $this->getApplicationHealthMetrics($fjPage);

        require BASE_PATH . '/src/Views/admin/system-overview.php';
    }

    /**
     * Issue rows for log entries named by an integrity check (at most the first 100, to bound memory on massive failures).
     */
    private function logIssues(array $logIds, string $type): array
    {
        if ($logIds === []) {
            return [];
        }

        // Look the entries up with placeholders
        $limitedIds = array_map('intval', array_slice($logIds, 0, 100));
        $placeholders = implode(',', array_fill(0, count($limitedIds), '?'));
        $stmt = Database::getInstance()->query("SELECT dl.*, d.tracking_code, d.title as document_title, u.name as user_name FROM document_logs dl LEFT JOIN documents d ON dl.document_id = d.id LEFT JOIN users u ON dl.user_id = u.id WHERE dl.id IN ($placeholders)", $limitedIds);

        // One row per entry
        $issues = [];
        foreach ($stmt->fetchAll() as $log) {
            $issues[] = [
                'type' => $type,
                'tracking_code' => $log['tracking_code'],
                'title' => $log['document_title'] ?? 'Unknown',
                'description' => "Action: {$log['action']}",
                'log_id' => $log['id'],
                'hash' => $log['hash'],
                'user_name' => $log['user_name']
            ];
        }

        return $issues;
    }

    /**
     * Issue rows for documents whose chain seal failed (at most the first 100).
     */
    private function chainSealIssues(array $trackingCodes): array
    {
        if ($trackingCodes === []) {
            return [];
        }

        // Look the documents up with placeholders
        $limitedCodes = array_slice($trackingCodes, 0, 100);
        $placeholders = implode(',', array_fill(0, count($limitedCodes), '?'));
        $stmt = Database::getInstance()->query("SELECT tracking_code, title, status FROM documents WHERE tracking_code IN ($placeholders)", array_values($limitedCodes));

        // One row per document
        $issues = [];
        foreach ($stmt->fetchAll() as $doc) {
            $issues[] = [
                'type' => 'Chain Seal Mismatch',
                'tracking_code' => $doc['tracking_code'],
                'title' => $doc['title'],
                'description' => "Status: {$doc['status']}",
                'log_id' => null,
                'hash' => null,
                'user_name' => null
            ];
        }

        return $issues;
    }

    private function getApplicationHealthMetrics($fjPage = 1)
    {
        $db = Database::getInstance();
        
        // 1. Average Processing Time (Removed as requested)

        // 2. Failed Jobs
        $failedJobsCount = $db->query("SELECT COUNT(*) as count FROM failed_jobs")->fetch()['count'];
        $fjPaginator = new \App\Common\Utils\Paginator($failedJobsCount, 10, $fjPage, '?fj_page=(:num)&' . http_build_query(array_diff_key($_GET, ['fj_page' => ''])));
        
        $limit = $fjPaginator->getLimit();
        $offset = $fjPaginator->getOffset();
        $failedJobs = $db->query("SELECT * FROM failed_jobs ORDER BY failed_at DESC LIMIT $limit OFFSET $offset")->fetchAll();

        return [
            'failed_jobs_count' => $failedJobsCount,
            'failed_jobs' => $failedJobs,
            'failed_jobs_paginator' => $fjPaginator,
            'cache_status' => $this->checkCacheHealth(),
        ];
    }

    private function checkCacheHealth(): bool
    {
        try {
            \App\Common\Cache\Cache::put('system_health_check', 'ok', 10);
            $val = \App\Common\Cache\Cache::get('system_health_check');
            $isWritable = is_writable(BASE_PATH . '/cache');
            return ($val === 'ok' && $isWritable);
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function deleteFailedJob($id)
    {
        $db = Database::getInstance();
        $db->query("DELETE FROM failed_jobs WHERE id = :id", ['id' => $id]);
        header('Location: /system-overview');
        exit;
    }

    public function deleteAllFailedJobs()
    {
        $db = Database::getInstance();
        $db->query("TRUNCATE TABLE failed_jobs");
        header('Location: /system-overview');
        exit;
    }

    public function debugLog($id)
    {
        $db = Database::getInstance();
        $log = $db->query("SELECT * FROM document_logs WHERE id = :id", ['id' => $id])->fetch();
        
        if (!$log) {
            header('Content-Type: application/json');
            echo json_encode(['error' => 'Log not found']);
            exit;
        }

        $lastLog = $db->query("SELECT * FROM document_logs WHERE document_id = :doc_id AND id < :id ORDER BY id DESC LIMIT 1", [
            'doc_id' => $log['document_id'],
            'id' => $log['id']
        ])->fetch();

        // Rebuild the block's inputs exactly as the auditor does (format v2)
        $previousHash = $lastLog ? $lastLog['hash'] : HashChainService::GENESIS_HASH;
        $userId = $log['user_id'] !== null ? (int) $log['user_id'] : null;
        $epoch = HashChainService::logTimestamp($log['created_at']);
        $remarks = (string) ($log['remarks'] ?? '');

        $hashInput = HashChainService::chainHashInput((int) $log['document_id'], $userId, $log['action'], $epoch, $previousHash, (string) $log['document_state_hash'], $remarks, (string) $log['signature']);
        $recalculatedHash = HashChainService::chainHash((int) $log['document_id'], $userId, $log['action'], $epoch, $previousHash, (string) $log['document_state_hash'], $remarks, (string) $log['signature']);

        // Verify the signature too, so the debugger explains signature failures and not only hash failures
        $message = HashChainService::signedMessage((int) $log['document_id'], $log['action'], $epoch, $previousHash, (string) $log['document_state_hash'], $remarks);
        $verification = DigitalSignatureService::verifySignature($userId, $log['created_at'], $message, $log['signature']);

        header('Content-Type: application/json');
        echo json_encode([
            'stored_hash' => $log['hash'],
            'recalculated_hash' => $recalculatedHash,
            'match' => $log['hash'] === $recalculatedHash,
            'components' => [
                'document_id' => $log['document_id'],
                'user_id' => $log['user_id'] ?? 'system',
                'action' => $log['action'],
                'created_at' => $log['created_at'],
                'epoch (hashed)' => $epoch,
                'previous_hash' => $previousHash,
                'document_state_hash' => $log['document_state_hash'],
                'remarks' => $remarks,
                'signature' => $log['signature'],
                'signature_valid' => $verification['valid'] ? 'yes' : 'NO',
                'verified_with' => $verification['key_source'],
            ],
            'raw_data_string' => json_encode($hashInput, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        ]);
        exit;
    }

    public function runIntegrityCheck()
    {
        // One check at a time: a request while one runs gets that check, so the page shows its progress
        header('Content-Type: application/json');
        try {
            $check = \App\Modules\Integrity\IntegrityCheckService::startOrAttach(isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null);
        } catch (\App\Modules\Integrity\IntegrityCheckStoppingException $e) {
            http_response_code(409);
            echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
            exit;
        }

        echo json_encode([
            'status' => 'success',
            'message' => $check['attached'] ? 'An integrity check is already running.' : 'Integrity check started.',
            'job_id' => $check['job_id'],
            'attached' => $check['attached'],
        ]);
        exit;
    }

    /**
     * The queued or running Integrity Check, so a page that loads while it runs shows its progress ({job_id: null} when none).
     */
    public function getActiveIntegrityCheck()
    {
        header('Content-Type: application/json');
        echo json_encode(\App\Modules\Integrity\IntegrityCheckService::active() ?? ['job_id' => null]);
        exit;
    }

    public function getIntegrityCheckStatus($jobId)
    {
        $db = Database::getInstance();
        $check = $db->query("SELECT * FROM integrity_checks WHERE id = :id", ['id' => $jobId])->fetch();
        
        header('Content-Type: application/json');
        echo json_encode($check);
        exit;
    }

    public function cancelIntegrityCheck($jobId)
    {
        $db = Database::getInstance();
        $cancelled = $db->query("UPDATE integrity_checks SET status = 'cancelled', updated_at = NOW() WHERE id = :id AND status IN ('queued', 'processing')", ['id' => $jobId])->rowCount();

        header('Content-Type: application/json');
        // Too late (finishing or already ended): the page keeps showing the check until it ends
        if ($cancelled === 0) {
            http_response_code(409);
            echo json_encode(['status' => 'error', 'message' => 'The check could not be cancelled: it is already finishing or has ended.']);
            exit;
        }
        echo json_encode(['status' => 'success']);
        exit;
    }

    public function getIntegrityCheckResults()
    {
        $result = [
            'verified_percentage' => 'N/A',
            'last_checked' => 'Never',
        ];

        if (file_exists(\App\Modules\Integrity\Jobs\IntegrityCheckJob::resultPath())) {
            $result = json_decode(file_get_contents(\App\Modules\Integrity\Jobs\IntegrityCheckJob::resultPath()), true);
        }

        header('Content-Type: application/json');
        echo json_encode($result);
        exit;
    }

    public function getDbPerformanceData()
    {
        $service = new \App\Modules\System\DatabasePerformanceService();
        $period = $_GET['period'] ?? 'daily';
        
        header('Content-Type: application/json');
        echo json_encode($service->getChartData($period));
        exit;
    }

    public function exportDbPerformanceMetrics()
    {
        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="database-performance-metrics-' . date('Y-m-d-His') . '.csv"');

        $out = fopen('php://output', 'w');
        // The escape character is passed explicitly (empty = RFC 4180 quoting): PHP 8.4+ deprecates leaving it out,
        // and with errors displayed the notice would be written into the middle of the CSV
        fputcsv($out, ['id', 'connections', 'avg_query_time_ms', 'slow_queries', 'created_at'], ',', '"', '');

        $db = Database::getInstance();
        $stmt = $db->query("SELECT * FROM database_metrics ORDER BY id ASC");
        
        while ($row = $stmt->fetch()) {
            fputcsv($out, [
                $row['id'],
                $row['connections'],
                $row['avg_query_time_ms'],
                $row['slow_queries'],
                $row['created_at'],
            ], ',', '"', '');
        }
        fclose($out);
        exit;
    }

    public function freeze($tracking_code)
    {
        $currentUser = \App\Modules\Users\UserModel::findById($_SESSION['user_id'] ?? 0);
        $submittedPin = $_POST['pin'] ?? '';
        $pin = \App\Modules\Users\SecurityPinCacheService::resolvePin($submittedPin);

        if (empty($pin)) {
            $_SESSION['error'] = "Security PIN is required.";
            header("Location: " . \App\Common\Http\SafeRedirect::refererOr("/documents/{$tracking_code}"));
            exit;
        }

        try {
            $workflow = new \App\Modules\Documents\DocumentWorkflowService();
            $workflow->freezeDocument($tracking_code, $currentUser, $pin);
            
            $_SESSION['success'] = "Document {$tracking_code} has been frozen.";
        } catch (\Exception $e) {
            if (str_contains($e->getMessage(), 'Action Denied')) {
                $_SESSION['console_error'] = $e->getMessage();
            } else {
                $_SESSION['error'] = document_message($tracking_code, $e->getMessage());
            }
        }
        
        $referer = \App\Common\Http\SafeRedirect::refererOr("/documents/{$tracking_code}");
        header("Location: $referer");
        exit;
    }

    public function unfreeze($tracking_code)
    {
        $currentUser = \App\Modules\Users\UserModel::findById($_SESSION['user_id'] ?? 0);
        $submittedPin = $_POST['pin'] ?? '';
        $pin = \App\Modules\Users\SecurityPinCacheService::resolvePin($submittedPin);

        if (empty($pin)) {
            $_SESSION['error'] = "Security PIN is required.";
            header("Location: " . \App\Common\Http\SafeRedirect::refererOr("/documents/{$tracking_code}"));
            exit;
        }

        try {
            $workflow = new \App\Modules\Documents\DocumentWorkflowService();
            $previousStatus = $workflow->unfreezeDocument($tracking_code, $currentUser, $pin);
            
            $_SESSION['success'] = "Document {$tracking_code} has been unfrozen and restored to " . ucfirst($previousStatus) . ".";
        } catch (\Exception $e) {
            if (str_contains($e->getMessage(), 'Action Denied')) {
                $_SESSION['console_error'] = $e->getMessage();
            } else {
                $_SESSION['error'] = document_message($tracking_code, $e->getMessage());
            }
        }
        
        $referer = \App\Common\Http\SafeRedirect::refererOr("/documents/{$tracking_code}");
        header("Location: $referer");
        exit;
    }

    public function freezeAll()
    {
        $currentUser = \App\Modules\Users\UserModel::findById($_SESSION['user_id'] ?? 0);
        $submittedPin = $_POST['pin'] ?? '';
        $pin = \App\Modules\Users\SecurityPinCacheService::resolvePin($submittedPin);

        if (empty($pin)) {
            $_SESSION['error'] = "Security PIN is required.";
            header("Location: /system-overview");
            exit;
        }

        $db = Database::getInstance();
        $workflow = new \App\Modules\Documents\DocumentWorkflowService();
        
        $integrityCheckResult = [];
        if (file_exists(\App\Modules\Integrity\Jobs\IntegrityCheckJob::resultPath())) {
            $integrityCheckResult = json_decode(file_get_contents(\App\Modules\Integrity\Jobs\IntegrityCheckJob::resultPath()), true);
        }

        $trackingCodesToFreeze = [];

        // Collect documents from live state tampering
        if (!empty($integrityCheckResult['mismatched_document_tracking_codes'])) {
            foreach ($integrityCheckResult['mismatched_document_tracking_codes'] as $code) {
                $trackingCodesToFreeze[$code] = true;
            }
        }

        // Collect documents whose chain seal failed and still fails (one sealed since the check is left alone)
        foreach (\App\Modules\Integrity\SealRecheck::failingChainSealCodes($integrityCheckResult['invalid_chain_seal_tracking_codes'] ?? []) as $code) {
            $trackingCodesToFreeze[$code] = true;
        }

        // Collect documents from hash chain corruption and from entries whose seal failed and still fails
        $corruptLogIds = array_merge(
            $integrityCheckResult['mismatched_ids'] ?? [],
            \App\Modules\Integrity\SealRecheck::failingEntrySealIds(array_slice($integrityCheckResult['invalid_entry_seal_ids'] ?? [], 0, 100))
        );
        if (!empty($corruptLogIds)) {
            $limitedIds = array_slice($corruptLogIds, 0, 100);
            $ids = implode(',', array_map('intval', $limitedIds));
            if ($ids) {
                $stmt = $db->query("SELECT d.tracking_code FROM document_logs dl JOIN documents d ON dl.document_id = d.id WHERE dl.id IN ($ids)");
                while ($row = $stmt->fetch()) {
                    if ($row['tracking_code']) {
                        $trackingCodesToFreeze[$row['tracking_code']] = true;
                    }
                }
            }
        }

        $frozenCount = 0;
        $throttled = false;
        foreach (array_keys($trackingCodesToFreeze) as $code) {
            try {
                $workflow->freezeDocument($code, $currentUser, $pin);
                $frozenCount++;
            } catch (\Exception $e) {
                // A PIN timeout applies to every remaining document, so stop and report it
                if ($e->getMessage() === \App\Modules\Auth\AttemptThrottleService::MESSAGE) {
                    $throttled = true;
                    break;
                }
                // Ignore if it's already frozen or if permission issues arise
            }
        }

        // Surface a PIN timeout instead of a misleading success count
        if ($throttled) {
            $_SESSION['error'] = \App\Modules\Auth\AttemptThrottleService::MESSAGE;
            header("Location: /system-overview");
            exit;
        }

        $_SESSION['success'] = "Successfully frozen $frozenCount documents with integrity issues.";
        header("Location: /system-overview");
        exit;
    }

    public function autoResolve($tracking_code)
    {
        $currentUser = \App\Modules\Users\UserModel::findById($_SESSION['user_id'] ?? 0);
        $submittedPin = $_POST['pin'] ?? '';
        $pin = \App\Modules\Users\SecurityPinCacheService::resolvePin($submittedPin);

        if (empty($pin)) {
            $_SESSION['error'] = "Security PIN is required.";
            header('Location: /system-overview');
            exit;
        }

        try {
            $workflow = new \App\Modules\Documents\DocumentWorkflowService();
            $previousStatus = $workflow->autoResolveDocument($tracking_code, $currentUser, $pin);
            $_SESSION['success'] = "Document {$tracking_code} auto-resolved successfully. Restored from snapshot and unfrozen (Status: " . ucfirst($previousStatus) . ").";
        } catch (\Exception $e) {
            $_SESSION['error'] = document_message($tracking_code, $e->getMessage());
        }
        header('Location: /system-overview');
        exit;
    }

    public function clearPersonalCache()
    {
        $userId = $_SESSION['user_id'] ?? 'guest';
        $prefix = "cache_" . ($userId === 'guest' ? 'guest' : "user_{$userId}");
        
        $cacheDir = \App\Common\Middleware\CacheMiddleware::cacheDir() . '/';
        if (is_dir($cacheDir)) {
            $files = glob($cacheDir . $prefix . '_*.html');
            foreach ($files as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
        
        $_SESSION['success'] = "Your personalized cache has been cleared successfully.";
        
        $referer = \App\Common\Http\SafeRedirect::refererOr('/');
        header("Location: " . $referer);
        exit;
    }
}
