<?php
/** Fence C2: berkas penanda C2_FENCE di direktori ini
 *  menghentikan SEMUA jalur tulis C2 (notify, rematch,
 *  worker) dengan 503 / lewati-putaran. Dipakai saat
 *  cutover dan rollback (desain 08 §13.13(53)/(55)).
 *  Transaksi yang sudah berjalan TIDAK dibunuh — fence
 *  hanya menutup pintu masuk baru (drain). */
function c2_fence_active(): bool
{
    return file_exists(__DIR__ . '/C2_FENCE');
}
function c2_fence_guard_http(): void
{
    if (c2_fence_active()) {
        http_response_code(503);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' => 'C2_FENCE', 'message' => 'jalur tulis C2 ditutup sementara (cutover/rollback)']);
        exit;
    }
}
/** RB-17: pemeriksaan fence di TITIK TULIS. Dipanggil
 *  sesudah begin_transaction() dan tepat sebelum
 *  commit() di matcher/apply — menutup jendela request
 *  yang sudah lolos guard HTTP sebelum fence naik.
 *  Melempar; penangkap di tiap fungsi me-rollback dan
 *  mengembalikan penolakan tanpa efek (baris log tetap
 *  bisa didorong ulang sesudah fence dicabut). */
function c2_fence_check_commit(): void
{
    if (file_exists(__DIR__ . '/C2_FENCE')) throw new RuntimeException('C2_FENCE aktif — tulis C2 ditolak (cutover/rollback)');
}
