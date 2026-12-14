<?php
/**
 * Documents with missing seals, sorted by the newest Integrity Check, with the actions to seal them.
 *
 * Expects $sealing: the check result's `sealing` array (not null); `queued` true while a bulk seal job runs.
 */
$sealableCount = (int) $sealing['expected'] + (int) $sealing['expected_checkpoint'];
$groupTotal = $sealableCount + (int) $sealing['review'] + (int) $sealing['refused'];
if ($groupTotal === 0) {
    return;
}
$csrfToken = htmlspecialchars($_SESSION['csrf_token'] ?? '');
?>
<div class="mt-4 p-3 border border-amber-300 dark:border-amber-700 rounded-lg text-left">
    <h3 class="text-sm font-bold text-gray-800 dark:text-gray-100 mb-2">Documents with missing seals</h3>
    <dl class="grid grid-cols-2 gap-x-4 gap-y-1 text-sm">
        <dt class="text-gray-500 dark:text-gray-400">Expected (from before sealing)</dt>
        <dd class="text-right font-mono"><?= number_format((int) $sealing['expected']) ?></dd>
        <dt class="text-gray-500 dark:text-gray-400">Expected, matches the checkpoint</dt>
        <dd class="text-right font-mono"><?= number_format((int) $sealing['expected_checkpoint']) ?></dd>
        <dt class="text-gray-500 dark:text-gray-400">Needs review</dt>
        <dd class="text-right font-mono <?= $sealing['review'] > 0 ? 'text-amber-600 font-bold' : '' ?>"><?= number_format((int) $sealing['review']) ?></dd>
        <dt class="text-gray-500 dark:text-gray-400">Refused (chain does not verify)</dt>
        <dd class="text-right font-mono <?= $sealing['refused'] > 0 ? 'text-red-500 font-bold' : '' ?>"><?= number_format((int) $sealing['refused']) ?></dd>
    </dl>

    <?php if ($sealableCount > 0 && !empty($sealing['queued'])): ?>
        <p class="mt-3 w-full px-4 py-2 text-center text-sm font-semibold text-gray-600 dark:text-gray-300 bg-gray-100 dark:bg-gray-700 rounded-md" role="status">Sealing <?= number_format($sealableCount) ?> document<?= $sealableCount === 1 ? '' : 's' ?> in the background. You will be notified when it finishes.</p>
    <?php elseif ($sealableCount > 0): ?>
        <form action="/system-health/seal-unsealed" method="POST" class="sign-action mt-3" data-message="Enter your Security PIN to seal <?= number_format($sealableCount) ?> document(s) from the newest Integrity Check.">
            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
            <input type="hidden" name="check_id" value="<?= htmlspecialchars((string) $sealing['check_id']) ?>">
            <input type="hidden" name="pin" class="sign-pin-input">
            <button type="submit" class="w-full inline-flex items-center justify-center px-4 py-2 bg-accent-1 hover:bg-accent-1-active text-white text-sm font-semibold rounded-md focus:outline-none focus:ring-2 focus:ring-accent-1">Seal <?= number_format($sealableCount) ?> document<?= $sealableCount === 1 ? '' : 's' ?></button>
        </form>
    <?php endif; ?>

    <?php if ((int) $sealing['review'] > 0): ?>
        <?php // Review documents are looked at and selected in the review modal (system-overview.php), 25 per page ?>
        <button type="button" id="open-review-modal" data-check-id="<?= htmlspecialchars((string) $sealing['check_id']) ?>" class="mt-3 w-full inline-flex items-center justify-center px-4 py-2 border border-accent-1 text-accent-1 hover:bg-accent-1 hover:text-white text-sm font-semibold rounded-md focus:outline-none focus:ring-2 focus:ring-accent-1">Review <?= number_format((int) $sealing['review']) ?> document<?= (int) $sealing['review'] === 1 ? '' : 's' ?></button>
    <?php endif; ?>

    <?php if ($sealing['refused_documents'] !== []): ?>
        <h4 class="text-xs font-bold uppercase text-gray-500 dark:text-gray-400 mt-4 mb-1">Refused</h4>
        <ul class="space-y-1 text-sm">
            <?php foreach ($sealing['refused_documents'] as [$code, $reason]): ?>
                <li><span class="font-mono"><?= htmlspecialchars((string) $code) ?></span>: <span class="text-red-500"><?= htmlspecialchars((string) $reason) ?></span></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</div>
