import pathlib
p=pathlib.Path.home()/"workspace/pl28d-work/mvp-p1/audit56-regresi-work/dev2-fix/qris_apply.php"
s=p.read_text()
# Jalur fungsi klaim per-event hilang (sesudah klaim spent ditanam)
old1="""            $noteFc3 = mb_substr('ditolak (lapisan klaim per-event tidak tersedia): fungsi klaim hilang — pelunasan ditahan, periksa manual', 0, 255);
            $updF3 = $db->prepare("UPDATE qris_notif_log SET apply_note = ? WHERE id = ?");
            $updF3->bind_param('si', $noteFc3, $logId);
            $updF3->execute(); $updF3->close();
            c2_fence_check_commit();
            $db->commit();"""
new1="""            $noteFc3 = mb_substr('ditolak (lapisan klaim per-event tidak tersedia): fungsi klaim hilang — pelunasan ditahan, periksa manual', 0, 255);
            // Audit56 regresi: rollback dulu agar klaim spent/resi yang
            // baru ditanam transaksi ini tidak ikut persisten pada
            // penolakan; catatan karantina ditulis transaksi baru.
            $db->rollback();
            $db->begin_transaction();
            $updF3 = $db->prepare("UPDATE qris_notif_log SET apply_note = ? WHERE id = ? AND applied_at IS NULL");
            $updF3->bind_param('si', $noteFc3, $logId);
            $updF3->execute(); $updF3->close();
            c2_fence_check_commit();
            $db->commit();"""
assert old1 in s; s=s.replace(old1,new1)
old2="""            $noteEv = mb_substr('diduga retarget/bayar ganda (klaim per-event durable): ' . (string)$evErr, 0, 255);
            $updEv = $db->prepare("UPDATE qris_notif_log SET match_status = 'logged', apply_note = ? WHERE id = ? AND applied_at IS NULL");
            $updEv->bind_param('si', $noteEv, $logId);
            $updEv->execute(); $updEv->close();
            c2_fence_check_commit();
            $db->commit();"""
new2="""            $noteEv = mb_substr('diduga retarget/bayar ganda (klaim per-event durable): ' . (string)$evErr, 0, 255);
            // Audit56 regresi: rollback dulu agar klaim spent/resi yang
            // baru ditanam transaksi ini tidak ikut persisten pada
            // penolakan event-claim (sebelumnya commit karantina
            // mengesahkan klaim spent log yang ditolak, memblokir
            // nominal untuk pembayaran sah berikutnya). Klaim lama
            // yang sudah commit tidak terpengaruh rollback.
            $db->rollback();
            $db->begin_transaction();
            $updEv = $db->prepare("UPDATE qris_notif_log SET match_status = 'logged', apply_note = ? WHERE id = ? AND applied_at IS NULL");
            $updEv->bind_param('si', $noteEv, $logId);
            $updEv->execute(); $updEv->close();
            c2_fence_check_commit();
            $db->commit();"""
assert old2 in s; s=s.replace(old2,new2)
p.write_text(s); print("patched")
