<?php

namespace App\Modules\Integrity\Jobs;

use App\Common\Config\Config;
use App\Common\Database\Database;
use App\Modules\Integrity\ChainHeadJournal;
use App\Modules\Integrity\DigitalSignatureService;
use App\Modules\Integrity\HashChainService;
use App\Modules\System\SystemAuditService;

/**
 * Chain-head checkpoints: external evidence for the per-document hash chains.
 *
 * Independent chains cannot detect that a chain's newest entries (or a whole chain) were deleted,
 * because nothing links to them. A checkpoint records every document's current head hash in a
 * file outside the database, signed with the server key. Verification then requires every
 * recorded head to still exist in its chain. Copy checkpoint files off this machine (USB, email,
 * print) to make them independent of a database administrator.
 *
 * A head that has disappeared stays in every later checkpoint, so a deletion keeps being reported until the entries are
 * back, a backup is restored, or an administrator accepts it (scripts/create-checkpoint.php --accept-missing).
 */
class ChainCheckpointJob
{
    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    // System audit log events: heads carried over as missing, missing heads accepted, a checkpoint file that was altered
    public const MISSING_EVENT = 'checkpoint_heads_missing';
    public const ACCEPTED_EVENT = 'checkpoint_heads_accepted';
    public const ALTERED_EVENT = 'checkpoint_altered';

    // System audit log events after which older heads may be gone for a good reason
    public const SEEDED_EVENT = 'documents_seeded';
    private const REPLACING_EVENTS = ['backup_restored', self::SEEDED_EVENT];

    // Document ids listed in one audit log line or result
    private const MAX_LISTED_IDS = 1000;

    /**
     * Directory that holds checkpoint files.
     *
     * The test suite (app.env = testing) uses its own directory, so test checkpoints are never
     * picked up as the real app's latest checkpoint.
     */
    public static function directory(): string
    {
        return Config::isTesting() ? Config::testPath('checkpoints') : BASE_PATH . '/storage/checkpoints';
    }

    /**
     * Write a new checkpoint of all chain heads and return its file path.
     *
     * The last checkpoint and the journal are compared with the database first; a head that is missing keeps its place in
     * the new checkpoint instead of the document's current head. Missing entries of the journal stay in the journal too,
     * because a checkpoint holds one head per document.
     *
     * One creation at a time (worker, export, command line): the journal is trimmed by the size read at the start.
     *
     * @param bool $acceptMissing drop the missing heads after all (an administrator has looked into them)
     * @param callable|null $onMissing receives the ids of every document whose missing heads are kept or accepted here, when there are any
     */
    public function create(bool $acceptMissing = false, ?callable $onMissing = null): string
    {
        if (!is_dir(self::directory())) {
            mkdir(self::directory(), 0755, true);
        }
        $lock = fopen(self::directory() . '/.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('The checkpoint folder could not be locked.');
        }
        try {
            return $this->createLocked($acceptMissing, $onMissing);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * The work of create(), while the checkpoint lock is held.
     */
    private function createLocked(bool $acceptMissing, ?callable $onMissing): string
    {
        ChainHeadJournal::flush();
        $journal = ChainHeadJournal::read();
        $missingHeads = $this->unexplainedMissingHeads($journal['entries']);
        $missing = self::firstByDocument($missingHeads);
        if ($missing !== []) {
            if ($onMissing !== null) {
                $onMissing(array_keys($missing));
            }
            SystemAuditService::record($acceptMissing ? self::ACCEPTED_EVENT : self::MISSING_EVENT, [
                'documents' => count($missing),
                'document_ids' => array_slice(array_keys($missing), 0, self::MAX_LISTED_IDS),
            ]);
        }

        $db = Database::getInstance();

        // Newest entry of every document's chain
        $rows = $db->query(
            "SELECT dl.document_id, dl.hash
             FROM document_logs dl
             JOIN (SELECT document_id, MAX(id) AS max_id FROM document_logs GROUP BY document_id) heads
               ON heads.max_id = dl.id
             ORDER BY dl.document_id ASC"
        )->fetchAll();

        $heads = [];
        foreach ($rows as $row) {
            $heads[(string) $row['document_id']] = $row['hash'];
        }
        if (!$acceptMissing) {
            $heads = array_replace($heads, $missing);
            ksort($heads);
        }

        // Root over the ordered head list, signed together with the checkpoint time
        $createdAt = (new \DateTimeImmutable('now', new \DateTimeZone(HashChainService::APP_TIMEZONE)))->format('Y-m-d H:i:s');
        $root = hash('sha256', json_encode($heads, self::JSON_FLAGS));
        $signature = DigitalSignatureService::signAsSystem("checkpoint|{$createdAt}|{$root}");

        // Write the checkpoint file under another name first, so an incomplete one never counts as a checkpoint
        $path = self::directory() . '/checkpoint-' . str_replace([' ', ':'], ['_', ''], $createdAt) . '.json';
        $contents = json_encode([
            'created_at' => $createdAt,
            'document_count' => count($heads),
            'root' => $root,
            'signature' => $signature,
            'heads' => $heads
        ], self::JSON_FLAGS | JSON_PRETTY_PRINT);
        if (@file_put_contents($path . '.tmp', $contents) !== strlen($contents) || !rename($path . '.tmp', $path)) {
            @unlink($path . '.tmp');
            throw new \RuntimeException("The checkpoint could not be written to {$path}.");
        }

        // The checkpoint now holds what the journal lines recorded, except the entries that are missing
        $stillMissing = $acceptMissing ? [] : array_filter($missingHeads, fn ($head) => $head['journaled']);
        ChainHeadJournal::trim($journal['bytes'], array_map(fn ($head) => array_intersect_key($head, ['ts' => 1, 'document_id' => 1, 'hash' => 1]), array_values($stillMissing)));

        return $path;
    }

    /**
     * Heads of the last intact checkpoint and of the journal that are no longer in the database, except those recorded
     * before the newest restore or reseed.
     *
     * @param array $journalEntries the entries of ChainHeadJournal::read()
     * @return array<int, array{ts: string, document_id: int, hash: string, journaled: bool}>
     */
    private function unexplainedMissingHeads(array $journalEntries): array
    {
        $recorded = [];
        foreach (array_reverse($this->paths()) as $path) {
            $checkpoint = json_decode((string) file_get_contents($path), true);
            if (is_array($checkpoint) && self::isIntact($checkpoint)) {
                foreach ($checkpoint['heads'] as $documentId => $hash) {
                    $recorded[] = ['ts' => $checkpoint['created_at'], 'document_id' => (int) $documentId, 'hash' => $hash, 'journaled' => false];
                }
                break;
            }
            // Fall back to the one before it, and leave a trace
            SystemAuditService::record(self::ALTERED_EVENT, ['file' => basename($path)]);
        }

        $replacedAt = $this->lastReplacedAt();
        $journaled = array_map(fn ($entry) => $entry + ['journaled' => true], $journalEntries);
        $recorded = array_filter([...$recorded, ...$journaled], fn ($head) => self::time($head['ts']) > $replacedAt);

        return self::missingHeads($recorded);
    }

    /**
     * Unix time of the newest restore or reseed in the system audit log; 0 when there is none or the log does not verify.
     */
    private function lastReplacedAt(): int
    {
        $times = [0];
        foreach (self::REPLACING_EVENTS as $event) {
            $latest = SystemAuditService::latest($event, []);
            if ($latest['verified'] && (string) $latest['ts'] !== '') {
                $times[] = self::time($latest['ts']);
            }
        }

        return max($times);
    }

    /**
     * Unix time of a checkpoint time (Asia/Manila, no offset) or an ISO-8601 time.
     */
    private static function time(string $value): int
    {
        return (new \DateTimeImmutable($value, new \DateTimeZone(HashChainService::APP_TIMEZONE)))->getTimestamp();
    }

    /**
     * Which of the given heads are not in document_logs any more.
     *
     * @param array<int, array{document_id: int, hash: string}> $heads
     * @return array the missing ones, unchanged and in the same order
     */
    private static function missingHeads(array $heads): array
    {
        $db = Database::getInstance();
        $missing = [];
        foreach (array_chunk($heads, 1000) as $chunk) {
            $conditions = implode(' OR ', array_fill(0, count($chunk), '(document_id = ? AND hash = ?)'));
            $params = [];
            foreach ($chunk as $head) {
                array_push($params, (int) $head['document_id'], $head['hash']);
            }
            $found = [];
            foreach ($db->query("SELECT document_id, hash FROM document_logs WHERE {$conditions}", $params)->fetchAll() as $row) {
                $found[$row['document_id'] . '|' . $row['hash']] = true;
            }
            foreach ($chunk as $head) {
                if (!isset($found[$head['document_id'] . '|' . $head['hash']])) {
                    $missing[] = $head;
                }
            }
        }

        return $missing;
    }

    /**
     * Document id => hash of its first head in the list.
     *
     * @return array<int, string>
     */
    private static function firstByDocument(array $heads): array
    {
        $first = [];
        foreach ($heads as $head) {
            $first[(int) $head['document_id']] ??= $head['hash'];
        }

        return $first;
    }

    /**
     * The newest checkpoint's time and heads (document id => head hash), or null when there is none or it does not verify.
     *
     * @return array{created_at: string, heads: array<string, string>}|null
     */
    public function latestIntactHeads(): ?array
    {
        $path = $this->newestPath();
        if ($path === null) {
            return null;
        }
        $checkpoint = json_decode((string) file_get_contents($path), true);
        if (!is_array($checkpoint) || !self::isIntact($checkpoint)) {
            return null;
        }

        return ['created_at' => (string) $checkpoint['created_at'], 'heads' => (array) ($checkpoint['heads'] ?? [])];
    }

    /**
     * The newest checkpoint file (names sort chronologically), or null when there is none.
     */
    private function newestPath(): ?string
    {
        $files = $this->paths();

        return $files === [] ? null : end($files);
    }

    /**
     * Every checkpoint file, oldest first.
     *
     * @return string[]
     */
    private function paths(): array
    {
        $files = glob(self::directory() . '/checkpoint-*.json') ?: [];
        sort($files);

        return $files;
    }

    /**
     * Whether a checkpoint is untouched: its root recomputes from its heads and the server signature verifies.
     */
    private static function isIntact(array $checkpoint): bool
    {
        $heads = $checkpoint['heads'] ?? [];
        $root = hash('sha256', json_encode($heads, self::JSON_FLAGS));
        $publicKey = base64_decode(Config::get('app', 'system_signing_public', ''), true);
        $signature = base64_decode((string) ($checkpoint['signature'] ?? ''), true);
        if ($root !== ($checkpoint['root'] ?? null) || $publicKey === false || $signature === false
            || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }

        return sodium_crypto_sign_verify_detached($signature, 'checkpoint|' . ($checkpoint['created_at'] ?? '') . "|{$root}", $publicKey);
    }

    /**
     * Verify the newest checkpoint and the entries journaled since it against the current chains.
     *
     * @return array|null null when no checkpoint exists yet and no journaled entry is missing
     */
    public function verifyLatest(): ?array
    {
        ChainHeadJournal::flush();
        $journalEntries = ChainHeadJournal::read()['entries'];
        $path = $this->newestPath();
        if ($path === null) {
            $missing = self::firstByDocument(self::missingHeads($journalEntries));

            return $missing === [] ? null : [
                'file' => null,
                'created_at' => null,
                'document_count' => 0,
                'file_intact' => true,
                'missing_heads' => count($missing),
                'missing_document_ids' => array_slice(array_keys($missing), 0, self::MAX_LISTED_IDS),
            ];
        }
        $checkpoint = json_decode((string) file_get_contents($path), true);

        $result = [
            'file' => basename($path),
            'created_at' => $checkpoint['created_at'] ?? null,
            'document_count' => count($checkpoint['heads'] ?? []),
            'file_intact' => false,
            'missing_heads' => 0,
            'missing_document_ids' => []
        ];

        // 1. The file itself must be untouched: root recomputes and the server signature verifies
        $heads = $checkpoint['heads'] ?? [];
        $result['file_intact'] = self::isIntact((array) $checkpoint);

        // 2. Every recorded head must still exist in its document's chain, and so must every entry written since
        $recorded = $journalEntries;
        foreach ($heads as $documentId => $hash) {
            $recorded[] = ['document_id' => (int) $documentId, 'hash' => $hash];
        }
        $missing = self::firstByDocument(self::missingHeads($recorded));
        $result['missing_heads'] = count($missing);
        $result['missing_document_ids'] = array_slice(array_keys($missing), 0, self::MAX_LISTED_IDS);

        return $result;
    }
}
