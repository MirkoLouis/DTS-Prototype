<?php

namespace App\Modules\Integrity;

/**
 * Every entry of a document carries a valid seal, but a signature cannot be checked: the signer's key period was changed,
 * or the server's signing key was replaced. The document itself is untouched, so the action is refused and nothing is
 * frozen, through the same path as DocumentNotSealedException.
 */
class SigningKeyNotVerifiedException extends DocumentNotSealedException
{
    // Message shown to the user
    public const KEY_MESSAGE = 'A signing key used on this document cannot be verified. The document was not changed; ask the administrator to check the signing keys (Integrity Check, "Changed accounts").';

    public function __construct()
    {
        // Skip the parent constructor, which sets the "not sealed yet" message
        \RuntimeException::__construct(self::KEY_MESSAGE);
    }
}
