<?php
// Audit93 staging: cermin protokol klien checkpoint CAS v2.
// Implementasi runtime terintegrasi ada di release_authority.php
// (paylist_checkpoint_* di choke-point audit_append, kedua tree
// identik); berkas ini referensi protokol yang sama untuk
// peninjau. Aturan: checkpoint SETIAP append journal termasuk
// receipt_check; pre-gate latest persis tail; ack CAS prev
// seq/head/checkpoint; ack hilang diulang identik; suffix
// tertunda hanya --checkpoint-recover disabled operator.
// GET /latest + ack terautentikasi HMAC dua arah.

function paylist_checkpoint_kinds_ref() {
    return ['authority_genesis', 'origin_reservation',
        'origin_takeover', 'release_decision', 'release_outcome',
        'receipt_check', 'handoff_hold_closed'];
}
// Request POST /checkpoint v2 (hmac atas kanonik semua field
// selain hmac): v, authority_id, genesis_sha256, seq,
// head_sha256, kind, prev_seq, prev_head_sha256,
// prev_checkpoint_sha256. Sink menolak seq bukan prev_seq+1,
// prev bukan tail persis, kind asing, HMAC salah; retry persis
// record tercommit dedupe. GET /latest wajib header X-CP-Ts +
// X-CP-Auth=HMAC({op,authority_id,genesis_sha256,ts}); respons
// + ack ditandatangani HMAC dan wajib diverifikasi klien.
