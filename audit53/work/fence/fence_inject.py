#!/usr/bin/env python3
"""
Injeksi sintetis stale-fence supervisor Paylist (audit53, staging saja).

Transkripsi deterministik loop vonis supervisor audit52/D33
(run_bounded.patched.php sha256 0f454c9a... / worker_supervisor.patched.php
a4c57efa...; loop dari "$timedOut = false;" identik kecuali komentar).
Jam virtual + snapshot /proc + status leader + quiescence disuntik;
TIDAK ada proses live, fault live, produksi, kirim, replay, atau capture.

Yang ditranskripsi persis urutannya:
  loop utama: snapshot -> scanIncomplete? -> persist -> status ->
    leaderPgid null && elapsed>2.0 -> polling segar maks 3 dtk
    (partial/exit/pgid/deadline, urutan cek sama) -> deadline -> usleep 10ms
  pasca-loop: snapshot, fallback pgid=sid=leader, snapshot, persist
  vonis: procPartial > pgidMissing > timedOut > descendant-sesudah-exit;
    tidak quiet -> 125 fence kotor tanpa ack;
    fencing/timedOut -> fence sendiri dibersihkan, TANPA ack, 125/124
      (fence host tinggal kotor sampai clear-verify);
    exit anak 124/125/126 -> tanpa ack; selain itu ack + clear + exit anak.
Fence: pf_acquire O_EXCL (fence ada -> tolak 126), dipegang selama run
termasuk grace; clear-verify model dari dokumentasi audit52-d33
(hanya sesudah quiescence terverifikasi) -- wrapper host TIDAK dieksekusi.
"""
import itertools, json, sys

LEADER = 8  # pid leader gen3872 di log audit52-d33

class Fence:
    """Model pf_acquire/pf_clear_own + fence host kotor + clear-verify."""
    def __init__(self):
        self.held = False          # fence job/container terpegang run aktif
        self.host_dirty = False    # fence host kotor (exit abnormal tanpa ack)
        self.spawns = 0
        self.active_writers = 0
        self.max_writers = 0
        self.refused = 0
    def acquire(self):
        if self.held or self.host_dirty:
            self.refused += 1
            return False  # 126
        self.held = True
        self.spawns += 1
        self.active_writers += 1
        self.max_writers = max(self.max_writers, self.active_writers)
        return True
    def release_run(self, ack):
        # Run selesai: writer berhenti. Ack positif -> host clear.
        # Tanpa ack (125/124/abnormal) -> fence host tinggal kotor.
        self.active_writers -= 1
        self.held = False
        if not ack:
            self.host_dirty = True
    def clear_verify(self, quiescence_verified):
        if self.host_dirty and quiescence_verified and self.active_writers == 0:
            self.host_dirty = False
            return True
        return False

class Sim:
    def __init__(self, *, deadline=45.0, term_grace=0.2, pgid_grace=True,
                 snapshot_fn=None, status_fn=None, quiet_fn=None,
                 block_on_persist=None, block_on_usleep=None, leader_survives_term=False,
                 fence=None, attempts_during=None):
        self.t = 0.0; self.start = 0.0
        self.deadline = deadline; self.term_grace = term_grace
        self.pgid_grace = pgid_grace
        self.snapshot_fn = snapshot_fn or (lambda t, n: dict(present=True, setsid=True, incomplete=False, empty=False))
        self.status_fn = status_fn or (lambda t: (True, None))
        self.quiet_fn = quiet_fn or (lambda t, why: True)
        self.block_on_persist = dict(block_on_persist or {})  # nomor persist -> durasi blokir
        self.block_on_usleep = dict(block_on_usleep or {})    # nomor usleep -> durasi blokir
        self.leader_survives_term = leader_survives_term
        self.term_sent = False
        self.fence = fence or Fence()
        self.attempts_during = attempts_during or []     # waktu writer kedua mencoba acquire
        self.attempt_results = []
        self.leader_pgid = None; self.leader_sid = None
        self.scan_incomplete = False
        self.snapshots = 0; self.persist_count = 0; self.usleep_count = 0
        self.grace_snapshots = 0; self.in_grace = False
        self.terminate_why = None; self.events = []
        self.exit_code = None; self.ack = False; self.fencing_event = ""
        self.timed_out = False; self.pgid_missing = False; self.proc_partial = False
        self.quiet = False; self.fence_own_cleared = False; self.fence_dirty_own = False
        self.verdict_t = None; self.grace_entered_t = None; self.last_snapshot_t = None

    def now(self): return self.t
    def _attempts(self):
        while self.attempts_during and self.t >= self.attempts_during[0]:
            at = self.attempts_during.pop(0)
            ok = self.fence.acquire()
            if ok:  # seharusnya tidak terjadi selama run; catat sebagai overlap
                self.fence.active_writers -= 1; self.fence.held = True
            self.attempt_results.append((round(at, 3), ok))
    def snapshot(self):
        self.snapshots += 1
        if self.in_grace: self.grace_snapshots += 1
        self.last_snapshot_t = self.t
        s = self.snapshot_fn(self.t, self.snapshots)
        self.scan_incomplete = bool(s.get("incomplete"))
        if s.get("empty"):
            return False  # PHP: if (!$scan) return false; scanIncomplete dari pf_scan2
        if s.get("present") and s.get("setsid"):
            self.leader_pgid = LEADER; self.leader_sid = LEADER
        return True
    def persist(self, force=False):
        self.persist_count += 1
        self.t += self.block_on_persist.pop(self.persist_count, 0.0)
        self._attempts()
    def usleep(self, sec):
        self.usleep_count += 1
        self.t += sec + self.block_on_usleep.pop(self.usleep_count, 0.0)
        self._attempts()
    def eff_status(self):
        running, code = self.status_fn(self.t)
        if self.term_sent and not self.leader_survives_term:
            return (False, code if code is not None else 143)
        return (running, code)
    def terminate(self, why):
        self.terminate_why = why
        self.term_sent = True  # killObserved(15) sesudah snapshot+persist di PHP
        self.snapshot(); self.persist(force=True)
        self.events.append(f"t={self.t:.3f} TERM {why}")
        end = self.t + self.term_grace
        while self.t < end:
            self.snapshot()
            if self.quiet_fn(self.t, why): return True
            self.usleep(0.05)
        self.snapshot()
        if not self.quiet_fn(self.t, why):
            self.events.append(f"t={self.t:.3f} KILL {why}")
            end = self.t + 5
            while self.t < end:
                self.snapshot()
                if self.quiet_fn(self.t, why): break
                self.usleep(0.05)
        return self.quiet_fn(self.t, why)

    def run(self):
        assert self.fence.acquire(), "acquire awal harus berhasil"
        timed_out = pgid_missing = proc_partial = False
        exit_code = None
        while True:
            self.snapshot()
            if self.scan_incomplete: proc_partial = True; break
            self.persist()
            running, code = self.status_fn(self.t)
            if not running: exit_code = code; break
            if self.leader_pgid is None and self.now() - self.start > 2.0:
                if not self.pgid_grace:  # logika lama pra-D33 (kontrafaktual)
                    pgid_missing = True; break
                self.grace_entered_t = self.t
                grace_end = self.now() + 3.0
                resolved = False
                self.in_grace = True
                while self.now() < grace_end:
                    self.snapshot()
                    if self.scan_incomplete:
                        proc_partial = True; resolved = True; break
                    running, code = self.status_fn(self.t)
                    if not running:
                        exit_code = code; resolved = True; break
                    if self.leader_pgid is not None: break
                    if (self.now() - self.start) >= self.deadline:
                        timed_out = True; resolved = True; break
                    self.usleep(0.010)
                self.in_grace = False
                if resolved: break
                if self.leader_pgid is not None:
                    self.persist(force=True); continue
                pgid_missing = True; break
            if (self.now() - self.start) >= self.deadline:
                timed_out = True; break
            self.usleep(0.010)
        self.verdict_t = self.t
        # Pasca-loop persis PHP (scanIncomplete di sini TIDAK dicek ulang;
        # pf_quiescence yang menolak scan tak lengkap -> quiet=False).
        self.snapshot()
        if self.leader_pgid is None:
            self.leader_pgid = LEADER; self.leader_sid = LEADER
            self.snapshot()
        self.persist(force=True)
        fencing = ""; quiet = False
        if proc_partial:
            fencing = "proc-visibilitas-parsial"
            quiet = self.terminate("scan /proc tidak lengkap")
        elif pgid_missing:
            fencing = "pgid-hilang"
            quiet = self.terminate("PGID leader tidak terbaca")
        elif timed_out:
            quiet = self.terminate("deadline tercapai")
        else:
            quiet = self.quiet_fn(self.t, "leader-exit")
            if not quiet:
                fencing = "descendant-sesudah-leader-exit"
                quiet = self.terminate("descendant masih hidup")
        running, _ = self.eff_status()
        if running: quiet = False  # leader masih running sesudah KILL = survivor
        self.snapshot()
        quiet = quiet and self.quiet_fn(self.t, "reverify")
        self.timed_out, self.pgid_missing, self.proc_partial = timed_out, pgid_missing, proc_partial
        self.fencing_event, self.quiet = fencing, quiet
        if not quiet:
            self.fence_dirty_own = True
            self.exit_code = 125
        elif fencing or timed_out:
            self.fence_own_cleared = True
            self.exit_code = 125 if fencing else 124
        else:
            final = max(0, int(exit_code))
            if final in (124, 125, 126):
                self.fence_own_cleared = True
                self.exit_code = final
            else:
                self.ack = True
                self.fence_own_cleared = True
                self.exit_code = final
        self.fence.release_run(self.ack)
        return self

# --- Pembantu skenario -------------------------------------------------------
def snap(setsid_from=0.0, present_until=None, partial_at=None, empty=False):
    def f(t, n):
        return dict(present=(present_until is None or t < present_until),
                    setsid=(t >= setsid_from),
                    incomplete=(partial_at is not None and t >= partial_at),
                    empty=empty)
    return f
def status(exit_at=None, code=0):
    def f(t):
        return (True, None) if (exit_at is None or t < exit_at) else (False, code)
    return f

RESULTS = []
def check(name, cond, detail=""):
    RESULTS.append((name, bool(cond), detail))
    print(f"{'PASS' if cond else 'FAIL'}: {name}" + (f" -- {detail}" if detail else ""))
    return cond

def main():
    # A1. Replay gen3872: snapshot pra-setsid, supervisor terblokir 2,214 dtk
    #     sesudah snapshot (persist pertama), leader sehat sudah setsid.
    kw = dict(snapshot_fn=snap(setsid_from=0.05), status_fn=status(exit_at=2.6, code=0),
              block_on_persist={1: 2.214})
    r = Sim(**kw).run()
    check("A1 snapshot basi gen3872 sembuh via snapshot segar grace",
          r.exit_code == 0 and r.ack and not r.fencing_event and r.grace_snapshots >= 1,
          f"exit={r.exit_code} ack={r.ack} grace_snap={r.grace_snapshots} verdict_t={r.verdict_t:.3f}")
    r_old = Sim(pgid_grace=False, **kw).run()
    check("A1b kontrafaktual logika lama: injeksi sama -> pgid-hilang 125 tanpa ack",
          r_old.exit_code == 125 and r_old.pgid_missing and not r_old.ack and r_old.fence.host_dirty,
          f"exit={r_old.exit_code} verdict_t={r_old.verdict_t:.3f}")

    # A2. Blokir jauh lebih lama dari grace di loop luar: grace dihitung dari bangun.
    r = Sim(snapshot_fn=snap(setsid_from=0.05), status_fn=status(exit_at=11.0),
            block_on_persist={1: 10.0}).run()
    check("A2 blokir 10 dtk di loop luar tetap sembuh (grace dari saat bangun)",
          r.exit_code == 0 and r.ack, f"exit={r.exit_code} grace_masuk={r.grace_entered_t:.2f}")

    # A3. setsid leader sendiri kelaparan CPU, baru jalan t=2,5 (dalam grace).
    r = Sim(snapshot_fn=snap(setsid_from=2.5), status_fn=status(exit_at=3.0)).run()
    check("A3 setsid telat 2,5 dtk terbaca dalam grace, lanjut normal",
          r.exit_code == 0 and r.ack and not r.pgid_missing, f"exit={r.exit_code}")

    # A4. setsid tidak pernah terbaca, leader hidup: fail-closed sesudah grace.
    r = Sim(snapshot_fn=snap(setsid_from=999), status_fn=status()).run()
    check("A4 PGID tak pernah terbaca + leader hidup -> pgid-hilang 125 tanpa ack, host kotor",
          r.exit_code == 125 and r.pgid_missing and not r.ack and r.fence.host_dirty
          and 5.0 < r.verdict_t < 5.1,
          f"exit={r.exit_code} verdict_t={r.verdict_t:.3f} grace_snap={r.grace_snapshots}")

    # A5. TEMUAN RESIDUAL: deschedule DI DALAM grace sesudah snapshot null,
    #     melewati graceEnd. Leader sehat+sudah setsid, tetapi tidak ada
    #     snapshot segar sesudah bangun -> vonis pgid-hilang dari snapshot basi.
    #     usleep ke-201 = usleep pertama di dalam grace (200 usleep s.d. t=2,0;
    #     iterasi t=2,01 masuk grace). Blokir 4 dtk di situ.
    r = Sim(snapshot_fn=snap(setsid_from=2.5), status_fn=status(exit_at=30.0),
            block_on_usleep={201: 4.0}).run()
    check("A5 RESIDUAL deschedule di dalam grace lewati graceEnd -> pgid-hilang 125 "
          "walau leader sehat (fail-closed, BUKAN accepted)",
          r.exit_code == 125 and r.pgid_missing and not r.ack and r.fence.host_dirty,
          f"exit={r.exit_code} verdict_t={r.verdict_t:.3f} snapshot_terakhir_sebelum_vonis<=2.01")
    # A5b. Blokir di dalam grace tetapi bangun sebelum graceEnd: sembuh.
    r = Sim(snapshot_fn=snap(setsid_from=2.5), status_fn=status(exit_at=4.0),
            block_on_usleep={201: 1.0}).run()
    check("A5b deschedule di dalam grace, bangun sebelum graceEnd -> sembuh",
          r.exit_code == 0 and r.ack, f"exit={r.exit_code}")

    # A6. Leader mati selama blokir luar: status segar di grace = exit normal.
    r = Sim(snapshot_fn=snap(setsid_from=999, present_until=1.0),
            status_fn=status(exit_at=1.0, code=0), block_on_persist={1: 2.214}).run()
    check("A6 leader exit 0 selama blokir -> jalur exit normal + ack (quiet)",
          r.exit_code == 0 and r.ack and not r.fencing_event, f"exit={r.exit_code}")
    r = Sim(snapshot_fn=snap(setsid_from=999, present_until=1.0),
            status_fn=status(exit_at=1.0, code=7), block_on_persist={1: 2.214}).run()
    check("A6b leader exit 7 selama blokir -> exit 7 + ack (bukan 124/125/126)",
          r.exit_code == 7 and r.ack, f"exit={r.exit_code}")

    # A7. Scan kosong lengkap (tanpa incomplete): PGID tetap null -> pgid-hilang.
    r = Sim(snapshot_fn=snap(empty=True), status_fn=status()).run()
    check("A7 scan /proc kosong tanpa incomplete -> pgid-hilang 125 fail-closed",
          r.exit_code == 125 and r.pgid_missing and not r.ack, f"verdict_t={r.verdict_t:.3f}")

    # B. Leader exit
    r = Sim(snapshot_fn=snap(setsid_from=999, present_until=0.005),
            status_fn=status(exit_at=0.005, code=0)).run()
    check("B1 exit sangat cepat sebelum PGID terbaca -> fallback pgid=leader, ack",
          r.exit_code == 0 and r.ack, f"exit={r.exit_code}")
    r = Sim(snapshot_fn=snap(), status_fn=status(exit_at=0.5, code=0),
            quiet_fn=lambda t, why: why != "leader-exit").run()
    check("B2 leader exit 0, descendant hidup -> terminate, 125 tanpa ack",
          r.exit_code == 125 and r.fencing_event == "descendant-sesudah-leader-exit" and not r.ack,
          f"exit={r.exit_code} event={r.fencing_event}")
    r = Sim(snapshot_fn=snap(setsid_from=999), status_fn=status(exit_at=3.0, code=0),
            quiet_fn=lambda t, why: why != "leader-exit").run()
    check("B3 leader exit di dalam grace, descendant hidup -> 125 tanpa ack",
          r.exit_code == 125 and r.fencing_event == "descendant-sesudah-leader-exit" and not r.ack,
          f"exit={r.exit_code}")
    r = Sim(snapshot_fn=snap(setsid_from=999), status_fn=status(exit_at=3.0, code=125)).run()
    check("B4 leader exit 125 di dalam grace -> tanpa ack, host kotor",
          r.exit_code == 125 and not r.ack and r.fence.host_dirty and not r.fencing_event,
          f"exit={r.exit_code}")
    r = Sim(snapshot_fn=snap(), status_fn=status(exit_at=0.5, code=0),
            quiet_fn=lambda t, why: False).run()
    check("B5 survivor sesudah KILL (quiet tak pernah) -> 125 fence sendiri kotor",
          r.exit_code == 125 and r.fence_dirty_own and not r.ack, f"exit={r.exit_code} t={r.t:.2f}")
    r = Sim(snapshot_fn=snap(setsid_from=999), status_fn=status(),
            leader_survives_term=True, quiet_fn=lambda t, why: True).run()
    check("B6 leader masih running sesudah terminate pgid-hilang -> quiet gugur, 125 kotor",
          r.exit_code == 125 and r.fence_dirty_own and not r.ack, f"exit={r.exit_code}")

    # C. Partial scan
    r = Sim(snapshot_fn=snap(partial_at=0.5), status_fn=status(exit_at=1.0)).run()
    check("C1 partial scan loop luar t<2 -> proc-visibilitas-parsial 125 tanpa ack",
          r.exit_code == 125 and r.proc_partial and not r.ack, f"verdict_t={r.verdict_t:.2f}")
    r = Sim(snapshot_fn=snap(setsid_from=999, partial_at=3.0), status_fn=status()).run()
    check("C2 partial scan di dalam grace -> procPartial (bukan pgidMissing) 125",
          r.exit_code == 125 and r.proc_partial and not r.pgid_missing and not r.ack,
          f"verdict_t={r.verdict_t:.2f}")
    r = Sim(snapshot_fn=snap(partial_at=3.0), status_fn=status(exit_at=4.0)).run()
    check("C3 partial scan sesudah PGID terbaca -> tetap 125 fail-closed",
          r.exit_code == 125 and r.proc_partial and not r.ack, f"verdict_t={r.verdict_t:.2f}")
    # C4 partial hanya muncul pada verifikasi quiescence pasca-loop:
    # pf_quiescence menolak scan tak lengkap -> tidak quiet -> 125 kotor.
    r = Sim(snapshot_fn=snap(), status_fn=status(exit_at=0.5, code=0),
            quiet_fn=lambda t, why: t < 0.5).run()
    check("C4 quiescence tak terbukti pasca-exit (model partial di pf_quiescence) -> 125 tanpa ack",
          r.exit_code == 125 and not r.ack, f"exit={r.exit_code}")
    r = Sim(snapshot_fn=lambda t, n: dict(present=True, setsid=True,
                                          incomplete=(0.50 <= t < 0.52), empty=False),
            status_fn=status(exit_at=1.0)).run()
    check("C5 partial transien satu snapshot -> langsung 125, tanpa retry (fail-closed)",
          r.exit_code == 125 and r.proc_partial and not r.ack, f"verdict_t={r.verdict_t:.2f}")

    # D. Grace vs deadline
    r = Sim(deadline=3.0, snapshot_fn=snap(setsid_from=999), status_fn=status()).run()
    check("D1 deadline 3 di dalam grace -> timedOut 124 (bukan pgid-hilang di 5)",
          r.exit_code == 124 and r.timed_out and not r.pgid_missing and not r.ack,
          f"verdict_t={r.verdict_t:.3f}")
    # Batas persis: cek pgid (elapsed>2) mendahului cek deadline di loop luar,
    # jadi deadline=2 tetap masuk grace sesaat, lalu cek deadline di dalam
    # grace langsung menang -- tanpa perpanjangan 3 dtk.
    r = Sim(deadline=2.0, snapshot_fn=snap(setsid_from=999), status_fn=status()).run()
    check("D2 deadline 2 = ambang pgid -> timedOut 124 segera, grace tak memperpanjang",
          r.exit_code == 124 and r.timed_out and not r.ack and r.verdict_t < 2.1,
          f"verdict_t={r.verdict_t:.3f} grace_masuk={r.grace_entered_t}")
    # Batas persis graceEnd=deadline: poll terakhir sebelum keduanya, lalu
    # usleep melewati keduanya -> label pgid-hilang 125, bukan timedOut 124.
    # Keduanya tanpa ack + fence host kotor; hanya label/exit yang beda.
    r = Sim(deadline=5.0, snapshot_fn=snap(setsid_from=999), status_fn=status()).run()
    check("D3 batas graceEnd=deadline=5 -> pgid-hilang 125 tanpa ack (label batas, fail-closed)",
          r.exit_code == 125 and r.pgid_missing and not r.ack and r.fence.host_dirty,
          f"verdict_t={r.verdict_t:.3f}")
    r = Sim(deadline=4.9, snapshot_fn=snap(setsid_from=999), status_fn=status()).run()
    check("D3b deadline 4,9 jelas di dalam grace -> timedOut 124",
          r.exit_code == 124 and r.timed_out and not r.pgid_missing and not r.ack,
          f"verdict_t={r.verdict_t:.3f}")
    r = Sim(deadline=4.0, snapshot_fn=snap(setsid_from=999), status_fn=status(),
            block_on_usleep={201: 4.0}).run()
    check("D4 blokir di grace melewati deadline+graceEnd -> pgid-hilang 125 "
          "(presedensi vonis, tetap fail-closed tanpa ack)",
          r.exit_code == 125 and r.pgid_missing and not r.ack, f"verdict_t={r.verdict_t:.3f}")
    r = Sim(deadline=3.0, snapshot_fn=snap(setsid_from=3.0), status_fn=status()).run()
    check("D5 PGID terbaca tepat di deadline -> lanjut loop luar -> timedOut 124",
          r.exit_code == 124 and r.timed_out and not r.ack, f"verdict_t={r.verdict_t:.3f}")
    r = Sim(deadline=4.0, snapshot_fn=snap(setsid_from=2.5), status_fn=status()).run()
    check("D6 grace tidak memperpanjang deadline run sehat -> 124 di t=4",
          r.exit_code == 124 and r.timed_out and abs(r.verdict_t - 4.0) < 0.02,
          f"verdict_t={r.verdict_t:.3f}")

    # E. Writer overlap / backlog berulang / recovery
    fence = Fence()
    r = Sim(snapshot_fn=snap(setsid_from=4.5), status_fn=status(exit_at=4.8),
            fence=fence, attempts_during=[2.5, 3.5, 4.5]).run()
    check("E1 writer kedua selama grace ditolak semua, maks 1 writer, run sembuh+ack",
          r.attempt_results == [(2.5, False), (3.5, False), (4.5, False)]
          and fence.max_writers == 1 and r.exit_code == 0 and r.ack,
          f"attempts={r.attempt_results} max_writers={fence.max_writers}")
    # Backlog berulang sesudah pgid-hilang: 5 tick ditolak, nol spawn baru.
    fence = Fence()
    r = Sim(snapshot_fn=snap(setsid_from=999), status_fn=status(exit_at=6.0), fence=fence).run()
    spawns_before = fence.spawns
    refused = [not fence.acquire() for _ in range(5)]
    check("E2 backlog 5 tick sesudah 125: semua ditolak 126, nol spawn, tanpa overlap",
          r.exit_code == 125 and all(refused) and fence.spawns == spawns_before
          and fence.max_writers == 1,
          f"spawns={fence.spawns} refused={fence.refused}")
    # Recovery: clear-verify tanpa quiescence ditolak; dengan quiescence lolos.
    cv_bad = fence.clear_verify(quiescence_verified=False)
    still_refused = not fence.acquire()
    cv_ok = fence.clear_verify(quiescence_verified=True)
    r2 = Sim(snapshot_fn=snap(), status_fn=status(exit_at=0.3), fence=fence).run()
    check("E3 recovery: clear-verify tanpa quiescence ditolak; sesudah terverifikasi "
          "run berikut normal ack",
          (not cv_bad) and still_refused and cv_ok and r2.exit_code == 0 and r2.ack
          and fence.max_writers == 1,
          f"cv_bad={cv_bad} cv_ok={cv_ok} exit2={r2.exit_code}")
    # Sesudah sembuh+ack, backlog berikut jalan tanpa clear-verify.
    fence = Fence()
    exits = []
    for _ in range(3):
        rr = Sim(snapshot_fn=snap(setsid_from=0.05), status_fn=status(exit_at=2.6),
                 block_on_persist={1: 2.214}, fence=fence).run()
        exits.append((rr.exit_code, rr.ack))
    check("E4 backlog stale berulang 3 run: semua sembuh+ack, fence tak menumpuk",
          exits == [(0, True)] * 3 and not fence.host_dirty and fence.spawns == 3
          and fence.max_writers == 1, f"exits={exits}")
    # pgid-hilang berulang tanpa clear: hanya run pertama yang spawn.
    fence = Fence()
    r = Sim(snapshot_fn=snap(setsid_from=999), status_fn=status(exit_at=6.0), fence=fence).run()
    blocked = [not fence.acquire() for _ in range(3)]
    check("E5 pgid-hilang tanpa clear-verify: tick berikut tak pernah spawn",
          r.exit_code == 125 and all(blocked) and fence.spawns == 1,
          f"spawns={fence.spawns}")

    # F. Sapuan grid deterministik: invarian fail-closed di semua kombinasi.
    combos = 0; violations = []; ack_cases = 0; pgid_cases = 0
    for block, setsid_from, exit_at, code in itertools.product(
            [0.0, 0.5, 1.9, 2.1, 3.0, 10.0],
            [0.0, 0.1, 2.5, 4.9, 5.2, 999.0],
            [None, 0.5, 3.0, 30.0],
            [0, 7, 125]):
        if exit_at is None and code != 0: continue
        combos += 1
        f = Fence()
        r = Sim(snapshot_fn=snap(setsid_from=setsid_from,
                                 present_until=exit_at),
                status_fn=status(exit_at=exit_at, code=code),
                block_on_persist={1: block} if block else {},
                fence=f, attempts_during=[2.5, 4.0]).run()
        if r.ack:
            ack_cases += 1
            if not (r.quiet and not r.fencing_event and not r.timed_out
                    and r.exit_code not in (124, 125, 126) and not f.host_dirty):
                violations.append((block, setsid_from, exit_at, code, "ack tak sah"))
        if r.exit_code in (124, 125) and r.ack:
            violations.append((block, setsid_from, exit_at, code, "ack pada abnormal"))
        if r.fencing_event or r.timed_out:
            if r.ack or not f.host_dirty:
                violations.append((block, setsid_from, exit_at, code, "fencing tanpa host kotor"))
        if f.max_writers > 1 or any(ok for _, ok in r.attempt_results):
            violations.append((block, setsid_from, exit_at, code, "writer overlap"))
        if r.pgid_missing: pgid_cases += 1
    check(f"F1 sapuan grid {combos} kombinasi: ack hanya exit normal+quiet, "
          "abnormal tanpa ack+host kotor, tanpa overlap",
          not violations, f"ack={ack_cases} pgid_hilang={pgid_cases} violations={violations[:3]}")

    passed = sum(1 for _, ok, _ in RESULTS if ok)
    print(f"\nHASIL: PASS={passed} FAIL={len(RESULTS)-passed} TOTAL={len(RESULTS)}")
    print(json.dumps({"pass": passed, "fail": len(RESULTS)-passed,
                      "grid_combos": combos, "grid_ack": ack_cases,
                      "grid_pgid_missing": pgid_cases}))
    return 0 if passed == len(RESULTS) else 1

if __name__ == "__main__":
    sys.exit(main())
