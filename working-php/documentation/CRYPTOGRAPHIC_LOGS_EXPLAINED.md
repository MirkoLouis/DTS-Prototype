# Cryptographic Logs in the DTS

How the DepEd Iligan Document Tracking System (DTS) seals workflow history, why that design is proportionate for administrative documents, and how it differs from “just encryption.”

Implementation reference (active codebase): `working-php/src/Modules/Integrity/HashChainService.php`, `working-php/src/Modules/Integrity/DigitalSignatureService.php`, `working-php/src/Modules/Integrity/PreActionIntegrityService.php`, `working-php/src/Modules/Documents/DocumentPolicy.php`, `working-php/src/Modules/Documents/DocumentWorkflowService.php`.

Related historical diagrams (Laravel-era reference): `backup-laravel/documentation/HASH_CHAIN_VISUALIZATION.md`.

---

## 1. Low level — How cryptographic logs work

This is not ordinary application logging (“user X clicked Y”). Each document maintains its **own** hash chain in `document_logs`. Chains are independent on purpose: a integrity failure on one folder freezes that document’s workflow, not the entire division.

Whenever a custody-relevant action occurs (Submitted, route finalized, Received, Processing Complete, Released, System Auto-Freeze), `HashChainService::createLog` builds a sealed log entry (log format v2) in five steps:

1. **State hash**: SHA-256 over critical document fields (tracking code, title, guest info, district, department, purpose, finalized route). This fingerprints *what* the document claimed to be at that moment.
2. **Parent lookup**: the hash of the document's newest log entry (`genesis_hash` for the first entry). It is read *before* signing, because the signature binds it.
3. **Signature**: the actor's Ed25519 private key (unlocked with their PIN) signs the message `json([document_id, action, epoch, previous_hash, state_hash, remarks])`. This attests *who* accepted *which* state, *when*, at *which position* in the chain, and *with what remarks*. System-initiated actions are signed with the server's own Ed25519 key (`SYSTEM_SIGNING_SECRET` in `.env`).
4. **Chain link**: the block hash is `sha256(json([document_id, user_id, action, epoch, previous_hash, state_hash, remarks, signature]))`. `epoch` is the Unix time of `created_at`, read explicitly in Asia/Manila time, so hashes do not depend on the server's timezone setting.
5. **Snapshot**: the document payload is stored on the log so an admin can Auto-Resolve back to a known-good sealed state.

Every writer (live workflow, seeders) and every verifier (integrity audit, hash debugger) builds these inputs through the same helpers: `HashChainService::signedMessage`, `chainHash` and `logTimestamp`.

Before staff or officers can mutate a document, `DocumentPolicy::process` (and related manage checks) run the **pre-action integrity check**: recompute the live state hash and compare it to the last sealed `document_state_hash`, check the chain seal, and verify every entry of the document's chain. On mismatch, the system automatically freezes the document. Verification is operational at the next handoff, not deferred to a nightly audit.

The full integrity audit (`IntegrityCheckJob`) re-derives every chain hash, verifies every signature against the key that was active at the time, compares live state, and checks the newest **chain-head checkpoint**. The worker runs it once a day and notifies the administrators when it finds a problem; an administrator can start it at any time. The checkpoint is a signed file in `storage/checkpoints/` listing every document's newest hash, written daily by the worker or manually with `php scripts/create-checkpoint.php`. If a listed hash no longer exists, entries were deleted. The audit only *reports*; freezing flagged documents stays an administrator decision ("Freeze All").

### Lifecycle ↔ cryptographic seal

| Step | Typical action | What gets sealed |
| :--- | :--- | :--- |
| Submission | Guest submits | Genesis log + initial state hash |
| Intake | Officer finalizes route | Signed “routing finalized” + updated state |
| Receive | QR scan at department | Signed receive on current state |
| Complete | Staff finishes step | Signed completion; chain advances |
| Release | Officer releases | Signed completion of custody |
| Tamper detected | Pre-action integrity check | System Auto-Freeze (halt workflow, signed by the server key) |

### Implementer map

| Component | Role |
| :--- | :--- |
| `HashChainService::calculateStateHash` | Fingerprint of critical document fields |
| `HashChainService::signedMessage` / `chainHash` / `logTimestamp` | The single definition of log format v2 |
| `DigitalSignatureService::signAction` / `signAsSystem` | Ed25519 attestation by a user (PIN) or the server key |
| `DigitalSignatureService::verifySignature` / `publicKeyAt` | Verify against the key active at the log's time |
| `HashChainService::createLog` | Append hash-chained, signed log + snapshot |
| `PreActionIntegrityService::passes` | Live row vs last sealed state hash |
| `PreActionIntegrityService::freezeTampered` | Halt workflow on mismatch |
| `DocumentPolicy::process` / `manage` | Pre-action integrity check before mutating actions |
| `ChainCheckpointJob` | Signed chain-head checkpoints; detects deleted entries |
| `users.private_key` + PIN | Encrypted key wrap (confidentiality only) |
| `SecurityPinCacheService::resolvePin` | Encrypted, session-bound PIN-cache token (`PIN_CACHE_DURATION`) |

---

## 2. High level — Why this exists (and is not overengineering)

A database alone is **mutable truth**. An admin, a compromised account, or direct SQL can rewrite `documents` or delete `document_logs`. Paper seals do not silently rewrite themselves; MySQL can. Cryptographic logs make digital custody behave like paper seals when the storage layer is hostile or fallible.

### The birth-certificate analogy

A birth certificate is not “proof a person is real” in one magical form. It is the tip of a **chain of attestations**:

- hospital / midwife attestation
- civil registry intake
- seals, serial numbers, wet signatures
- later authenticated copies, PSA verification, passports grounded on that record

Each step means: *this claim was accepted by this authority, at this time, under this identity*. Lose the chain and you lose the ability to prove the claim was not rewritten later.

DepEd documents (appointments, payroll packets, school credentials, and similar administrative instruments) work the same way. Their value is not a status enum (`pending` → `processing` → `completed`). Their value is a **verifiable sequence of custody steps**. Hash chaining makes that sequence tamper-evident; signatures make steps attributable; the pre-action integrity check makes verification part of daily operations.

### Proportionate design vs overengineering

For an internal Kanban board, append-only tables and ACLs may be enough. For documents that later justify pay, appointments, or legal standing, the threat model is “someone with DB access can rewrite history.” Silent rewrite is catastrophic.

Overengineering would look like public L1 blockchains, zero-knowledge proofs for “folder is in Accounting,” or vanity PKI. What DTS does maps paper rituals to digital seals:

| Paper world | DTS crypto |
| :--- | :--- |
| Seal / wet signature | Ed25519 + PIN |
| Serial + prior stamps | `previous_hash` chain |
| “Does this copy match the registry?” | state hash vs live row |
| Impound forged packet | automatic freezing |
| Reissue from registry copy | snapshot Auto-Resolve |

The PIN is the digital wet-signature ceremony: the actor attests that a receive/complete happened while the folder matched the sealed state. Without that ceremony, the log is only a blog post the server wrote about itself.

Cryptography here is not decoration. It encodes **institutional memory** so a digital folder has the same property as a sealed civil record: later parties can detect whether the story changed.

---

## 3. Key takeaways

### Cryptography vs encryption

**Encryption is a subset of cryptography**, not a synonym. DTS uses multiple cryptographic services; only key wrapping is encryption.

| Goal | Primitive in DTS | Encryption? |
| :--- | :--- | :--- |
| Keep the signing key secret at rest | AES-256-CBC with a key derived from the PIN by Argon2id | **Yes**: confidentiality only |
| Keep a cached PIN unreadable in the browser | XSalsa20-Poly1305 (sodium secretbox) under a per-session server key | **Yes**: confidentiality only |
| Detect altered document rows / broken log sequence | SHA-256 state hash + hash chain (`previous_hash`) | **No**: integrity |
| Detect deleted newest entries | Signed chain-head checkpoints | **No**: integrity |
| Prove who attested an action | Ed25519 detached signature over document, action, time, parent hash, state and remarks | **No**: authenticity / non-repudiation |

- Encryption answers: *can someone recover the private key from a DB dump without the PIN?*
- Hashing answers: *did anyone change sealed fields or break the log sequence?*
- Signatures answer: *did this key holder authorize this step on that state?*

The logs themselves are **not encrypted**. Auditors must be able to read them. Encrypting logs would hide content; hashing and signing make tampering *evident*. Different goals.

A lone SHA-256 of a row is only a strong checksum. The protocol becomes cryptographic custody when it also:

1. binds each step to prior steps (`previous_hash`)
2. binds each step to document meaning (`document_state_hash`)
3. binds each step to an identity (Ed25519 over document, action, time, parent hash, state and remarks)
4. verifies that binding before further state changes (pre-action integrity check)

Those four bindings deliver integrity, authenticity, and practical non-repudiation. Encryption never enters those steps — it only protects the pen (private key) so it is not left on the desk.

### Bottom line

- This is **true cryptography** (hashing + digital signatures + a verification protocol), with encryption as a supporting key-locker detail.
- It is **not blockchain cosplay**: per-document chains, no public ledger theater.
- It is **not overengineering** when the requirement is civil/administrative chain of custody under a mutable database.
- If you only need a ticket tracker, strip the seals. If you need birth-certificate-grade provenance for folders, seals and signatures are the product — not optional garnish.
