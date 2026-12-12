<?php
/**
 * Documents with missing seals, sorted by the newest Integrity Check, with the actions to seal them.
 *
 * Expects $sealing: the check result's `sealing` array (not null).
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

    <?php if ($sealableCount > 0): ?>
        <form action="/system-health/seal-unsealed" method="POST" class="sign-action mt-3" data-message="Enter your Security PIN to seal <?= number_format($sealableCount) ?> document(s) from the newest Integrity Check.">
            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
            <input type="hidden" name="check_id" value="<?= htmlspecialchars((string) $sealing['check_id']) ?>">
            <input type="hidden" name="pin" class="sign-pin-input">
            <button type="submit" class="w-full inline-flex items-center justify-center px-4 py-2 bg-accent-1 hover:bg-accent-1-active text-white text-sm font-semibold rounded-md focus:outline-none focus:ring-2 focus:ring-accent-1">Seal <?= number_format($sealableCount) ?> document<?= $sealableCount === 1 ? '' : 's' ?></button>
        </form>
    <?php endif; ?>

    <?php if ($sealing['review_tracking_codes'] !== []): ?>
        <h4 class="text-xs font-bold uppercase text-gray-500 dark:text-gray-400 mt-4 mb-1">Needs review</h4>
        <p class="text-xs text-gray-500 dark:text-gray-400 mb-2">Partly sealed, written after the database was sealed, or behind the checkpoint. Look at each one before sealing it.</p>
        <ul class="space-y-1 text-sm">
            <?php foreach ($sealing['review_tracking_codes'] as $code): ?>
                <li class="flex items-center justify-between gap-2">
                    <span class="font-mono"><?= htmlspecialchars((string) $code) ?></span>
                    <form action="/system-health/seal-document/<?= htmlspecialchars(rawurlencode((string) $code)) ?>" method="POST" class="sign-action" data-message="Enter your Security PIN to seal <?= htmlspecialchars((string) $code) ?>.">
                        <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
                        <input type="hidden" name="pin" class="sign-pin-input">
                        <button type="submit" class="px-2 py-1 text-xs font-semibold rounded border border-accent-1 text-accent-1 hover:bg-accent-1 hover:text-white focus:outline-none focus:ring-2 focus:ring-accent-1">Seal</button>
                    </form>
                </li>
            <?php endforeach; ?>
        </ul>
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
