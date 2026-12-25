<?php

namespace App\Modules\Integrity\Jobs;

use App\Common\Database\Database;
use App\Common\Security\IntegrityKey;
use App\Modules\Integrity\AccountSealService;
use App\Modules\Integrity\ChainSealService;
use App\Modules\Integrity\UnsealedDocumentClassifier;
use App\Modules\Integrity\ChainVerificationService;
use App\Modules\Integrity\DigitalSignatureService;
use App\Modules\Integrity\HashChainService;
use App\Modules\Integrity\IntegrityCheckService;
use App\Modules\Notifications\NotificationService;
use App\Modules\Integrity\Events\IntegrityCheckFailedEvent;
use App\Common\Events\EventDispatcher;

class IntegrityCheckJob
{
    // Maximum number of mismatch IDs to store in-memory and persist to the results JSON.
    // The audit still COUNTS all mismatches accurately beyond this cap; only the stored list is bounded.
    private const MAX_TRACKED_MISMATCHES = 1000;

    protected $integrityCheckId;

    public function __construct(string $integrityCheckId)
    {
        $this->integrityCheckId = $integrityCheckId;
    }

    /**
     * File listing the newest check's bulk-sealable document ids and that check's id (next to the result file).
     */
    public static function sealablePath(): string
    {
        return dirname(self::resultPath()) . '/integrity-sealable.json';
    }

    /**
     * File listing every review document of the newest check as [id, tracking code, reason], with that check's id
     * and the ids a seal job is working on (see ReviewList, which owns its format).
     */
    public static function reviewPath(): string
    {
        return dirname(self::resultPath()) . '/integrity-review.json';
    }

    // File that caches the latest audit result for the System Health pages.
    // The test suite (app.env = testing) writes its own file so test audits never replace the real result.
    public static function resultPath(): string
    {
        return \App\Common\Config\Config::isTesting() ? \App\Common\Config\Config::testPath('cache/integrity-check-result.json') : BASE_PATH . '/cache/integrity-check-result.json';
    }

    /**
     * Whether the admin cancelled this check (a separate method so a test can cancel at an exact moment).
     */
    protected function cancelRequested(): bool
    {
        $status = Database::getInstance()->query("SELECT status FROM integrity_checks WHERE id = :id", ['id' => $this->integrityCheckId])->fetchColumn();

        return $status === 'cancelled';
    }

    /**
     * Tell every administrator when the daily check (the one nobody asked for) found a problem.
     */
    private function reportScheduledCheck(array $results): void
    {
        $db = Database::getInstance();
        $requestedBy = $db->query('SELECT user_id FROM integrity_checks WHERE id = :id', ['id' => $this->integrityCheckId])->fetchColumn();
        if ($requestedBy !== null || IntegrityCheckService::allVerified($results)) {
            return;
        }
        $notifications = new NotificationService();
        foreach ($db->query("SELECT id FROM users WHERE role = 'admin' AND deactivated_at IS NULL")->fetchAll(\PDO::FETCH_COLUMN) as $adminId) {
            $notifications->notifyUser((int) $adminId, 'Integrity Check found a problem', 'The daily Integrity Check did not verify everything. Open System Overview to see what failed.', 'error', '/system-overview', 'Open System Overview');
        }
    }

    // Executes a full cryptographic audit of the system. Verifies the SHA-256 hash chain, 
    // Ed25519 signatures against historical public keys, and live document states.
    public function handle(): void
    {
        date_default_timezone_set('Asia/Manila');

        // Start every audit with fresh key histories, even inside a long-lived process
        DigitalSignatureService::clearKeyCache();
        $db = Database::getInstance();
        
        // Only a queued check starts: one cancelled while it waited stays cancelled
        $started = $db->query("UPDATE integrity_checks SET status = 'processing', progress = 5, updated_at = NOW() WHERE id = :id AND status = 'queued'", [
            'id' => $this->integrityCheckId
        ])->rowCount();
        if ($started === 0) {
            return;
        }

        try {
            $totalLogs = $db->query("SELECT COUNT(*) as c FROM document_logs")->fetch()['c'] ?? 0;
            $totalDocuments = $db->query("SELECT COUNT(*) as c FROM documents")->fetch()['c'] ?? 0;
            
            $invalidLogsCount = 0;
            $invalidSignaturesCount = 0;
            // Associative array used as a hashset for O(1) duplicate detection (replaces O(n) in_array calls).
            $mismatchedIdsSet = [];
            // Capped list stored for admin display — prevents a massive JSON blob from being written to the DB.
            $mismatchedIdsList = [];
            // True total mismatch count, accurate even when mismatches exceed MAX_TRACKED_MISMATCHES.
            $mismatchedIdsCount = 0;
            $liveStateErrorsCount = 0;
            $mismatchedDocumentTrackingCodes = [];
            
            // Keyed seals (entry seals and chain seals). Without the key nothing is verified and the result says so.
            $sealConfigured = IntegrityKey::isConfigured();
            // Whether the database is recorded as sealed (system audit log): only then is a missing seal tampering, not "unsealed"
            $databaseSealed = $sealConfigured && ChainSealService::databaseIsSealed();
            $invalidEntrySealsCount = 0;
            $invalidEntrySealIds = [];
            $unsealedEntriesCount = 0;
            $invalidChainSealsCount = 0;
            $invalidChainSealTrackingCodes = [];
            $unsealedDocumentsCount = 0;
            // Whether v1 chain seals are still accepted (decided once from the audit log) and how many documents are still on them
            $upgradeState = $sealConfigured ? ChainSealService::upgradeState() : ChainSealService::UPGRADE_PENDING;
            $oldVersionChainSealsCount = 0;

            // Documents with missing seals sorted by their evidence; only without a key is nothing sorted (nothing could be sealed)
            $sealingContext = $sealConfigured ? UnsealedDocumentClassifier::context() : null;
            $sealingCounts = array_fill_keys([UnsealedDocumentClassifier::EXPECTED, UnsealedDocumentClassifier::EXPECTED_CHECKPOINT, UnsealedDocumentClassifier::REVIEW, UnsealedDocumentClassifier::REFUSED], 0);
            $sealableDocumentIds = [];
            $checkpointDocumentIds = [];
            $reviewTrackingCodes = [];
            // Every review document (not capped): the review modal pages through it and may seal any of them
            $reviewDocuments = [];
            $refusedDocuments = [];

            $processedDocs = 0;
            $processedLogs = 0;

            if ($totalDocuments > 0) {
                $lastDocId = 0;
                $docChunkSize = 2000;
                
                while (true) {
                    // One snapshot for the documents and their entries: an action finished between the two reads is not a mismatch
                    $db->getConnection()->beginTransaction();
                    $docsStmt = $db->query("SELECT * FROM documents WHERE id > :last_id ORDER BY id ASC LIMIT " . $docChunkSize, ['last_id' => $lastDocId]);
                    $docsChunk = $docsStmt->fetchAll();
                    
                    if (empty($docsChunk)) {
                        $db->getConnection()->commit();
                        break;
                    }
                    
                    $docIds = array_column($docsChunk, 'id');
                    $placeholders = implode(',', array_fill(0, count($docIds), '?'));
                    
                    // Fetch all logs for this chunk of documents
                    $logsStmt = $db->query("SELECT dl.* FROM document_logs dl WHERE dl.document_id IN ($placeholders) ORDER BY dl.document_id ASC, dl.id ASC", $docIds);
                    $logsChunk = $logsStmt->fetchAll();
                    $db->getConnection()->commit();
                    // Read the keys after the entries, so a key created during the check is known
                    DigitalSignatureService::clearKeyCache();

                    // Group logs by document ID
                    $logsByDoc = [];
                    foreach ($logsChunk as $log) {
                        $logsByDoc[$log['document_id']][] = $log;
                    }
                    
                    foreach ($docsChunk as $documentData) {
                        $docId = $documentData['id'];
                        $lastDocId = $docId;
                        
                        // Looked for on every progress step (100 documents); a cancel after the last look is caught when finishing
                        if ($processedDocs % 100 === 0 && $this->cancelRequested()) {
                            throw new \Exception("Job cancelled by user.");
                        }

                        $docLogs = $logsByDoc[$docId] ?? [];
                        $expectedPreviousHash = HashChainService::GENESIS_HASH;
                        $latestStateHash = null;

                        // A document with log entries but no chain seal is "unsealed" (not yet sealed), not tampered
                        $documentUnsealed = $sealConfigured && !$databaseSealed && $docLogs !== [] && ((string) ($documentData['chain_seal'] ?? '')) === '';

                        foreach ($docLogs as $log) {
                            $isBadLog = false;

                            // Steps 1 and 2: block hash re-derived from the expected parent (not the stored previous_hash), the link, and the Ed25519 signature
                            $checks = ChainVerificationService::checkEntry($log, $expectedPreviousHash);
                            if (!$checks['hash'] || !$checks['link']) {
                                $invalidLogsCount++;
                                $isBadLog = true;
                            }
                            if (!$checks['signature']) {
                                $invalidSignaturesCount++;
                                $isBadLog = true;
                            }

                            // Record each failing log once, keeping the stored list bounded
                            if ($isBadLog && !isset($mismatchedIdsSet[$log['id']])) {
                                $mismatchedIdsSet[$log['id']] = true;
                                $mismatchedIdsCount++;
                                if ($mismatchedIdsCount <= self::MAX_TRACKED_MISMATCHES) {
                                    $mismatchedIdsList[] = $log['id'];
                                }
                            }

                            // Step 2b: the entry seal (HMAC of block hash and snapshot), counted apart from the hash and signature results;
                            // an entry without a seal in a document that is not sealed at all is merely "unsealed"
                            if ($sealConfigured && !ChainSealService::entrySealIsValid($log)) {
                                if ($documentUnsealed && ((string) ($log['seal'] ?? '')) === '') {
                                    $unsealedEntriesCount++;
                                } else {
                                    $invalidEntrySealsCount++;
                                    if ($invalidEntrySealsCount <= self::MAX_TRACKED_MISMATCHES) {
                                        $invalidEntrySealIds[] = $log['id'];
                                    }
                                }
                            }

                            $expectedPreviousHash = $log['hash'];
                            $latestStateHash = $log['document_state_hash'];
                            $processedLogs++;
                        }

                        // Step 2c: the chain seal over status, step, holder, decline reason, released-by and the chain head
                        $chainSealFailed = false;
                        if ($documentUnsealed) {
                            $unsealedDocumentsCount++;
                        } elseif ($sealConfigured) {
                            $newestLog = $docLogs === [] ? null : ['id' => end($docLogs)['id'], 'hash' => end($docLogs)['hash']];
                            $sealStatus = ChainSealService::sealStatus($documentData, $newestLog, count($docLogs), $upgradeState);
                            // A seal that verifies on the old version is counted apart: it is not a mismatch (the upgrade has not been run, or the audit log cannot say)
                            if ($sealStatus === ChainSealService::SEAL_OLD_VERSION || $sealStatus === ChainSealService::SEAL_OLD_VERSION_LOG_FAILED) {
                                $oldVersionChainSealsCount++;
                            }
                            // A document without entries on a sealed database was written, or emptied, outside the application
                            $chainSealFailed = $sealStatus === ChainSealService::SEAL_MISMATCH || ($docLogs === [] && $databaseSealed);
                        }
                        if ($chainSealFailed) {
                            $invalidChainSealsCount++;
                            if (count($invalidChainSealTrackingCodes) < self::MAX_TRACKED_MISMATCHES) {
                                $invalidChainSealTrackingCodes[] = $documentData['tracking_code'];
                            }
                        }

                        // Step 2d: a document with a missing seal is sorted into a sealing group
                        if ($sealingContext !== null && UnsealedDocumentClassifier::needsClassification($documentData, $docLogs)) {
                            $problem = ChainVerificationService::verifyChain($documentData, $docLogs, true);
                            $classification = UnsealedDocumentClassifier::classify($documentData, $docLogs, $problem, $sealingContext);
                            $sealingCounts[$classification['group']]++;
                            if (in_array($classification['group'], UnsealedDocumentClassifier::SEALABLE, true)) {
                                $sealableDocumentIds[] = (int) $docId;
                                if ($classification['group'] === UnsealedDocumentClassifier::EXPECTED_CHECKPOINT) {
                                    $checkpointDocumentIds[] = (int) $docId;
                                }
                            } elseif ($classification['group'] === UnsealedDocumentClassifier::REVIEW) {
                                $reviewDocuments[] = [(int) $docId, $documentData['tracking_code'], $classification['reason']];
                                if (count($reviewTrackingCodes) < self::MAX_TRACKED_MISMATCHES) {
                                    $reviewTrackingCodes[] = $documentData['tracking_code'];
                                }
                            } elseif ($classification['group'] === UnsealedDocumentClassifier::REFUSED && count($refusedDocuments) < self::MAX_TRACKED_MISMATCHES) {
                                $refusedDocuments[] = [$documentData['tracking_code'], $classification['reason']];
                            }
                        }

                        // Step 3: Compare the current live state against its last cryptographically sealed state
                        if ($latestStateHash) {
                            $currentStateHash = \App\Modules\Integrity\HashChainService::calculateStateHash($documentData);
                            
                            if ($currentStateHash !== $latestStateHash) {
                                // Fallback: Check JSON spacing artifact
                                $altDocumentData = $documentData;
                                if (is_string($altDocumentData['finalized_route'])) {
                                    $decoded = json_decode($altDocumentData['finalized_route'], true);
                                    if ($decoded !== null) {
                                        $altDocumentData['finalized_route'] = json_encode($decoded);
                                        $altStateHash = \App\Modules\Integrity\HashChainService::calculateStateHash($altDocumentData);
                                        if ($altStateHash === $latestStateHash) {
                                            $currentStateHash = $altStateHash;
                                        }
                                    }
                                }
                            }

                            // The submission and decline dates are not in the state hash; they follow from the signed entries
                            if ($currentStateHash !== $latestStateHash || !ChainVerificationService::datesMatch($documentData, $docLogs)) {
                                $liveStateErrorsCount++;
                                // Cap stored tracking codes to avoid an unbounded list in the results JSON
                                if (count($mismatchedDocumentTrackingCodes) < self::MAX_TRACKED_MISMATCHES) {
                                    $mismatchedDocumentTrackingCodes[] = $documentData['tracking_code'];
                                }
                                $documentObj = \App\Modules\Documents\DocumentModel::findById($documentData['id']);
                                EventDispatcher::dispatch(new IntegrityCheckFailedEvent($documentObj, 'Verification Scan'));
                            }
                        }
                        
                        $processedDocs++;
                        if ($processedDocs % 100 == 0) {
                            $percent = 5 + floor(($processedDocs / $totalDocuments) * 90);
                            $db->query("UPDATE integrity_checks SET progress = :p, updated_at = NOW() WHERE id = :id", [
                                'p' => $percent,
                                'id' => $this->integrityCheckId
                            ]);
                        }
                    } // End foreach docs
                } // End while true
            } // End if totalDocuments > 0

            // Use $mismatchedIdsCount (the true total) so the percentage stays accurate even when the stored list is capped
            $verifiedPercentage = ($totalLogs > 0) ? (($totalLogs - $mismatchedIdsCount) / $totalLogs) * 100 : 100;

            // Floor instead of round so a single failure can never be displayed as 100%
            $verifiedPercentage = floor($verifiedPercentage * 100) / 100;

            // Detect deleted chain heads against the newest signed checkpoint
            $checkpoint = (new ChainCheckpointJob())->verifyLatest();

            $results = [
                'verified_percentage' => $verifiedPercentage,
                'last_checked' => date('Y-m-d H:i:s'),
                'total_logs' => $totalLogs,
                'invalid_logs' => $invalidLogsCount,
                'invalid_signatures' => $invalidSignaturesCount,
                'mismatched_ids' => $mismatchedIdsList,
                'total_mismatched_ids' => $mismatchedIdsCount,
                'live_state_errors_count' => $liveStateErrorsCount,
                'mismatched_document_tracking_codes' => $mismatchedDocumentTrackingCodes,
                'checkpoint' => $checkpoint,
                // Keyed seals, reported next to (not mixed into) the hash and signature results; false means nothing was verified
                'seal_configured' => $sealConfigured,
                'database_sealed' => $databaseSealed,
                'invalid_entry_seals' => $invalidEntrySealsCount,
                'invalid_entry_seal_ids' => $invalidEntrySealIds,
                'unsealed_entries' => $unsealedEntriesCount,
                'invalid_chain_seals' => $invalidChainSealsCount,
                'invalid_chain_seal_tracking_codes' => $invalidChainSealTrackingCodes,
                'unsealed_documents' => $unsealedDocumentsCount,
                'chain_seals_old_version' => $oldVersionChainSealsCount,
                'chain_seals_upgraded' => $upgradeState === ChainSealService::UPGRADE_RECORDED,
                // Accounts and signing keys that fail their seal, by username
                'account_seals' => AccountSealService::audit(),
                // The system audit log lives outside the database, so the audit checks it too
                'audit_log' => \App\Modules\System\SystemAuditService::verify(),
                // Documents with missing seals by group (null without a key); the bulk-sealable ids go to sealablePath()
                'sealing' => $sealingContext === null ? null : [
                    'check_id' => $this->integrityCheckId,
                    'cutoff' => $sealingContext['cutoff'],
                    'expected' => $sealingCounts[UnsealedDocumentClassifier::EXPECTED],
                    'expected_checkpoint' => $sealingCounts[UnsealedDocumentClassifier::EXPECTED_CHECKPOINT],
                    'review' => $sealingCounts[UnsealedDocumentClassifier::REVIEW],
                    'refused' => $sealingCounts[UnsealedDocumentClassifier::REFUSED],
                    'review_tracking_codes' => $reviewTrackingCodes,
                    'refused_documents' => $refusedDocuments,
                ],
            ];

            // Claimed in one step: a check cancelled after the job's last look stays cancelled and writes nothing, so its
            // results never replace those of the newest check. 'finishing' still counts as running.
            $claimed = $db->query("UPDATE integrity_checks SET status = 'finishing', updated_at = NOW() WHERE id = :id AND status = 'processing'", [
                'id' => $this->integrityCheckId
            ])->rowCount();
            if ($claimed === 0) {
                return;
            }

            if (!is_dir(dirname(self::resultPath()))) {
                mkdir(dirname(self::resultPath()), 0777, true);
            }
            file_put_contents(self::resultPath(), json_encode($results));
            // Replaced by every check, so a seal request can only act on the newest check's list
            \App\Modules\Integrity\SealableList::write($this->integrityCheckId, $sealableDocumentIds, $checkpointDocumentIds);
            \App\Modules\Integrity\ReviewList::write($this->integrityCheckId, $reviewDocuments);

            $db->query("UPDATE integrity_checks SET status = 'completed', progress = 100, results = :res, updated_at = NOW() WHERE id = :id", [
                'res' => json_encode($results),
                'id' => $this->integrityCheckId
            ]);
            $this->reportScheduledCheck($results);

        } catch (\Throwable $e) {
            if ($db->getConnection()->inTransaction()) {
                $db->getConnection()->rollBack();
            }
            // A cancelled check stopped on purpose: it stays cancelled
            $db->query("UPDATE integrity_checks SET status = 'failed', error_message = :err, updated_at = NOW() WHERE id = :id AND status <> 'cancelled'", [
                'err' => $e->getMessage(),
                'id' => $this->integrityCheckId
            ]);
        }
    }
}
