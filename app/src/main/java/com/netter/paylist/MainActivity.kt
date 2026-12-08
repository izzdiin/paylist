package com.netter.paylist

import android.app.Activity
import android.app.AlarmManager
import android.app.PendingIntent
import android.app.job.JobInfo
import android.app.job.JobParameters
import android.app.job.JobScheduler
import android.app.job.JobService
import android.content.BroadcastReceiver
import android.content.ComponentName
import android.content.Context
import android.content.Intent
import android.graphics.Color
import android.graphics.Typeface
import android.graphics.drawable.GradientDrawable
import android.os.Bundle
import android.os.PersistableBundle
import android.os.SystemClock
import android.os.Handler
import android.os.Looper
import android.provider.Settings
import android.service.notification.NotificationListenerService
import android.view.Gravity
import android.view.View
import android.widget.Button
import android.widget.EditText
import android.widget.LinearLayout
import android.widget.ScrollView
import android.widget.TextView
import org.json.JSONObject

/**
 * Layar utama Paylist: kartu status (perangkat, antrean, kegagalan terakhir),
 * daftar rute berbentuk kartu (urutan = prioritas), tambah rute, pintas Akses
 * Notifikasi, dan log dua bagian (paket terdaftar vs belum terdaftar).
 * Semua tampilan dibangun dari kode
 * (tanpa layout XML). Daftar dibangun ulang tiap onResume supaya hasil edit
 * langsung terlihat.
 */
class MainActivity : Activity() {
    companion object {
        private val TEAL = Color.rgb(0, 131, 116)      // brand #008374
        private val TEAL_DARK = Color.rgb(0, 105, 92)
        private val DARK = Color.rgb(23, 42, 40)       // brand #172a28
        private val GRAY = Color.rgb(91, 107, 104)
        private val BG = Color.rgb(244, 246, 245)
        private val LINE = Color.rgb(214, 224, 221)
        private val RED = Color.rgb(185, 28, 28)
    }

    private fun dp(v: Int) = (v * resources.displayMetrics.density).toInt()

    private fun cardLayout(): LinearLayout = LinearLayout(this).apply {
        orientation = LinearLayout.VERTICAL
        setPadding(dp(16), dp(14), dp(16), dp(14))
        background = GradientDrawable().apply {
            setColor(Color.WHITE)
            cornerRadius = dp(14).toFloat()
            setStroke(dp(1), LINE)
        }
        val lp = LinearLayout.LayoutParams(
            LinearLayout.LayoutParams.MATCH_PARENT,
            LinearLayout.LayoutParams.WRAP_CONTENT
        )
        lp.setMargins(0, 0, 0, dp(12))
        layoutParams = lp
    }

    private fun primaryButton(text: String): Button = Button(this).apply {
        this.text = text
        setTextColor(Color.WHITE)
        setTypeface(typeface, Typeface.BOLD)
        background = GradientDrawable().apply {
            setColor(TEAL)
            cornerRadius = dp(10).toFloat()
        }
        val lp = LinearLayout.LayoutParams(
            LinearLayout.LayoutParams.MATCH_PARENT,
            LinearLayout.LayoutParams.WRAP_CONTENT
        )
        lp.setMargins(0, dp(6), 0, 0)
        layoutParams = lp
    }

    private fun ghostButton(text: String): Button = Button(this).apply {
        this.text = text
        setTextColor(TEAL_DARK)
        background = GradientDrawable().apply {
            setColor(Color.WHITE)
            cornerRadius = dp(10).toFloat()
            setStroke(dp(1), TEAL)
        }
    }

    private fun smallButton(text: String): Button = Button(this).apply {
        this.text = text
        textSize = 13f
        setTextColor(TEAL_DARK)
        background = GradientDrawable().apply {
            setColor(Color.rgb(232, 242, 240))
            cornerRadius = dp(8).toFloat()
        }
        val lp = LinearLayout.LayoutParams(
            0, LinearLayout.LayoutParams.WRAP_CONTENT, 1f
        )
        lp.setMargins(dp(3), dp(8), dp(3), 0)
        layoutParams = lp
    }

    /** Satu kartu log: judul + jumlah entri, isi 40 entri terakhir. */
    private fun logCardView(title: String, entries: List<LogEntry>): LinearLayout {
        val card = cardLayout()
        card.addView(TextView(this).apply {
            text = "$title (${entries.size})"
            textSize = 12f
            setTextColor(TEAL)
            setTypeface(typeface, Typeface.BOLD)
        })
        val fmt = java.text.SimpleDateFormat("HH:mm", java.util.Locale.US)
        val body = if (entries.isEmpty()) "(belum ada)"
        else entries.takeLast(40).joinToString("\n") { e ->
            val jam = if (e.t > 0) fmt.format(java.util.Date(e.t)) + " " else ""
            val kali = if (e.n > 1) " (×${e.n})" else ""
            "$jam${e.text}$kali"
        }
        card.addView(TextView(this).apply {
            text = body
            textSize = 12f
            setTextColor(DARK)
            setPadding(0, dp(6), 0, 0)
        })
        return card
    }

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        Store(this).seedIfFirstRun()
        HeartbeatReceiver.schedule(this)
    }

    override fun onResume() {
        super.onResume()
        buildUi()
    }

    private fun buildUi() {
        val store = Store(this)
        val root = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            setBackgroundColor(BG)
            setPadding(dp(16), dp(18), dp(16), dp(20))
        }

        root.addView(TextView(this).apply {
            text = "Paylist"
            textSize = 26f
            setTextColor(DARK)
            setTypeface(typeface, Typeface.BOLD)
        })
        root.addView(TextView(this).apply {
            text = "Payment Listener — meneruskan notifikasi pembayaran ke endpoint billing"
            textSize = 13f
            setTextColor(GRAY)
            setPadding(0, dp(2), 0, dp(14))
        })

        // --- Kartu status ---
        val statusCard = cardLayout()
        statusCard.addView(TextView(this).apply {
            text = "STATUS"
            textSize = 12f
            setTextColor(TEAL)
            setTypeface(typeface, Typeface.BOLD)
        })
        val deviceField = EditText(this).apply {
            hint = "Label perangkat (mis. g57)"
            setText(store.deviceLabel())
            textSize = 15f
        }
        statusCard.addView(deviceField)
        val saveDeviceBtn = ghostButton("Simpan Label Perangkat")
        saveDeviceBtn.setOnClickListener {
            store.setDeviceLabel(deviceField.text.toString())
            store.logLocal("label perangkat disimpan")
            buildUi()
        }
        statusCard.addView(saveDeviceBtn)
        val qSize = store.queue().size
        statusCard.addView(TextView(this).apply {
            text = if (qSize == 0) "Antrean pengiriman: bersih"
            else "Antrean pengiriman: $qSize item tertahan (dicoba lagi berkala)"
            textSize = 14f
            setTextColor(if (qSize == 0) DARK else RED)
            setPadding(0, dp(10), 0, 0)
        })
        val listenerNeedsRebind = store.listenerNeedsRebind()
        statusCard.addView(TextView(this).apply {
            text = when {
                store.listenerConnected() && !listenerNeedsRebind ->
                    "Listener notifikasi: tercatat tersambung (heuristik kesehatan)"
                store.listenerRebindRequestedAt() > 0L ->
                    "Listener notifikasi: rebind sudah diminta, belum terbukti tersambung"
                store.listenerConnected() ->
                    "Listener notifikasi: kesehatan basi — rebind akan diminta"
                store.listenerDisconnectedAt() > 0L ->
                    "Listener notifikasi: terputus — rebind akan diminta"
                else ->
                    "Listener notifikasi: belum pernah tersambung"
            }
            textSize = 14f
            setTextColor(if (listenerNeedsRebind) RED else DARK)
            setPadding(0, dp(4), 0, 0)
        })
        val failure = store.lastFailure()
        if (failure.isNotEmpty()) {
            statusCard.addView(TextView(this).apply {
                text = "Kegagalan terakhir: $failure"
                textSize = 13f
                setTextColor(RED)
                setPadding(0, dp(4), 0, 0)
            })
        }
        val rescan = store.lastRescan()
        if (rescan.isNotEmpty()) {
            statusCard.addView(TextView(this).apply {
                text = "Pindai ulang terakhir: $rescan"
                textSize = 13f
                setTextColor(GRAY)
                setPadding(0, dp(4), 0, 0)
            })
        }
        val rescanBtn = ghostButton("Pindai Ulang Notifikasi Aktif")
        rescanBtn.setOnClickListener {
            // Minta listener membaca ulang notifikasi yang masih aktif di
            // shade. Bila listener belum tersambung, requestRebind memicu
            // penyambungan — dan penyambungan selalu diikuti pindai otomatis.
            sendBroadcast(
                Intent(PaylistListenerService.ACTION_RESCAN).setPackage(packageName)
            )
            NotificationListenerService.requestRebind(
                ComponentName(this@MainActivity, PaylistListenerService::class.java)
            )
            store.logLocal("pindai ulang notifikasi aktif diminta dari layar utama")
            Handler(Looper.getMainLooper()).postDelayed({ buildUi() }, 2500)
        }
        statusCard.addView(rescanBtn)
        val notifBtn = primaryButton("Buka Pengaturan Akses Notifikasi")
        notifBtn.setOnClickListener {
            startActivity(Intent(Settings.ACTION_NOTIFICATION_LISTENER_SETTINGS))
        }
        statusCard.addView(notifBtn)
        root.addView(statusCard)

        // --- Daftar rute ---
        root.addView(TextView(this).apply {
            text = "RUTE (atas = prioritas pertama)"
            textSize = 12f
            setTextColor(TEAL)
            setTypeface(typeface, Typeface.BOLD)
            setPadding(0, dp(4), 0, dp(8))
        })
        val routes = store.routes()
        routes.forEachIndexed { i, r ->
            val card = cardLayout()
            val headRow = LinearLayout(this).apply {
                orientation = LinearLayout.HORIZONTAL
                gravity = Gravity.CENTER_VERTICAL
            }
            headRow.addView(TextView(this).apply {
                text = "${i + 1}. ${r.name}"
                textSize = 16f
                setTextColor(DARK)
                setTypeface(typeface, Typeface.BOLD)
                layoutParams = LinearLayout.LayoutParams(
                    0, LinearLayout.LayoutParams.WRAP_CONTENT, 1f
                )
            })
            headRow.addView(TextView(this).apply {
                text = if (r.enabled) "AKTIF" else "NONAKTIF"
                textSize = 11f
                setTextColor(Color.WHITE)
                setTypeface(typeface, Typeface.BOLD)
                setPadding(dp(8), dp(3), dp(8), dp(3))
                background = GradientDrawable().apply {
                    setColor(if (r.enabled) TEAL else GRAY)
                    cornerRadius = dp(9).toFloat()
                }
            })
            card.addView(headRow)
            card.addView(TextView(this).apply {
                text = "paket: ${r.packages.joinToString(", ")}\nurl: ${r.url}"
                textSize = 13f
                setTextColor(GRAY)
                setPadding(0, dp(4), 0, 0)
            })
            val row = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL }
            val editBtn = smallButton("Edit")
            editBtn.setOnClickListener {
                startActivity(
                    Intent(this@MainActivity, RouteEditActivity::class.java)
                        .putExtra("route_id", r.id)
                )
            }
            row.addView(editBtn)
            val upBtn = smallButton("▲ Naik")
            upBtn.setOnClickListener { store.moveRoute(r.id, -1); buildUi() }
            row.addView(upBtn)
            val downBtn = smallButton("▼ Turun")
            downBtn.setOnClickListener { store.moveRoute(r.id, +1); buildUi() }
            row.addView(downBtn)
            val testBtn = smallButton("Kirim Tes")
            testBtn.setOnClickListener {
                val payload = JSONObject().apply {
                    put("type", "test")
                    put("device", store.deviceLabel())
                    put("pkg", "test")
                    put("dedupe_key", "test-${r.id}-${System.currentTimeMillis()}")
                    put("title", "Tes")
                    put("text", "tes endpoint dari Paylist")
                }
                Sender(this@MainActivity).enqueueToRoute(payload, r.id)
                store.logLocal("tes diantrekan ke rute ${r.name}; hasil kirimnya tercatat di log ini")
                buildUi()
            }
            row.addView(testBtn)
            card.addView(row)
            root.addView(card)
        }

        val addBtn = primaryButton("+ Tambah Rute")
        addBtn.setOnClickListener {
            startActivity(Intent(this, RouteEditActivity::class.java))
        }
        root.addView(addBtn)

        // --- Log dua bagian (v2.3) ---
        // Pembagian dinilai dari daftar paket rute SAAT INI: entri berpaket
        // yang paketnya ada di rute mana pun (plus entri tanpa paket =
        // event rute/aplikasi) masuk bagian terdaftar; entri berpaket lain
        // masuk bagian belum terdaftar.
        val registeredPkgs = store.routes().flatMap { it.packages }.toSet()
        val allEntries = store.logEntries()
        val regEntries = allEntries.filter {
            it.pkg.isEmpty() || it.pkg in registeredPkgs
        }
        val unregEntries = allEntries.filter {
            it.pkg.isNotEmpty() && it.pkg !in registeredPkgs
        }
        root.addView(logCardView("LOG PAKET TERDAFTAR", regEntries))
        root.addView(logCardView("LOG PAKET BELUM TERDAFTAR", unregEntries))

        val shell = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            setBackgroundColor(BG)
        }
        shell.addView(ScrollView(this).apply {
            setBackgroundColor(BG)
            addView(root)
            layoutParams = LinearLayout.LayoutParams(
                LinearLayout.LayoutParams.MATCH_PARENT, 0, 1f
            )
        })
        shell.addView(bottomBar(this, selected = "beranda"))
        setContentView(shell)
    }
}

/** Bar bawah bersama sesuai mockup Opsi A: Beranda, Riwayat, Karantina, Setelan. */
fun bottomBar(activity: Activity, selected: String): LinearLayout {
    val density = activity.resources.displayMetrics.density
    fun dp(v: Int) = (v * density).toInt()
    val unresolved = Store(activity).terminalOutcomes().count {
        it.optString("outcome") != "matched"
    } + Store(activity).authoritativeQueue().count {
        val type = it.optJSONObject("payload")?.optString("type")
        type != "heartbeat" && type != "test"
    }
    val bar = LinearLayout(activity).apply {
        orientation = LinearLayout.HORIZONTAL
        setBackgroundColor(Color.WHITE)
        setPadding(dp(8), dp(6), dp(8), dp(8))
    }
    fun item(icon: String, label: String, key: String, action: () -> Unit): Button =
        Button(activity).apply {
            val badge = if (key == "riwayat" && unresolved > 0) " $unresolved" else ""
            text = "$icon\n$label$badge"
            textSize = 11f
            val isSelected = selected == key
            setTextColor(if (isSelected) Color.rgb(0, 131, 116) else Color.rgb(91, 107, 104))
            setTypeface(typeface, if (isSelected) Typeface.BOLD else Typeface.NORMAL)
            background = GradientDrawable().apply {
                setColor(if (isSelected) Color.rgb(232, 242, 240) else Color.WHITE)
                cornerRadius = dp(10).toFloat()
            }
            layoutParams = LinearLayout.LayoutParams(
                0, LinearLayout.LayoutParams.WRAP_CONTENT, 1f
            )
            setOnClickListener { action() }
        }
    bar.addView(item("⌂", "Beranda", "beranda") {
        if (selected != "beranda") {
            activity.startActivity(Intent(activity, MainActivity::class.java))
            activity.finish()
        }
    })
    bar.addView(item("↺", "Riwayat", "riwayat") {
        if (selected != "riwayat") {
            activity.startActivity(Intent(activity, HistoryActivity::class.java))
        }
    })
    bar.addView(item("▣", "Karantina", "karantina") {
        if (selected != "karantina") {
            activity.startActivity(
                Intent(activity, HistoryActivity::class.java)
                    .putExtra("filter", "karantina")
            )
        }
    })
    bar.addView(item("⚙", "Setelan", "setelan") {
        if (selected != "beranda") {
            activity.startActivity(Intent(activity, MainActivity::class.java))
            activity.finish()
        }
    })
    return bar
}

/**
 * Heartbeat tiap 15 menit ke SEMUA rute aktif, lalu jadwalkan berikutnya.
 * Audit 12: receiver tidak lagi memulai flush async/thread mentah lalu
 * kembali. Receiver hanya menjadwalkan alarm berikutnya dan job
 * JobScheduler persisted dengan constraint jaringan + backoff; job yang
 * sama (ID tetap) mencegah worker duplikat dan bertahan melewati
 * kematian proses/reboot.
 */
class HeartbeatReceiver : BroadcastReceiver() {
    override fun onReceive(ctx: Context, intent: Intent?) {
        val store = Store(ctx)
        try {
            if (store.listenerNeedsRebind()) {
                store.markListenerRebindRequested()
                NotificationListenerService.requestRebind(
                    ComponentName(ctx, PaylistListenerService::class.java)
                )
                store.logLocal("rebind listener diminta oleh heartbeat/boot; belum terbukti tersambung")
            }
            RetryJobService.schedule(
                ctx,
                heartbeat = intent?.action != Intent.ACTION_BOOT_COMPLETED
            )
        } finally {
            // Alarm berikutnya tetap dijadwalkan walau rebind/job gagal.
            schedule(ctx)
        }
    }

    companion object {
        fun schedule(ctx: Context) {
            val am = ctx.getSystemService(Context.ALARM_SERVICE) as AlarmManager
            val intent = Intent(ctx, HeartbeatReceiver::class.java)
            val pi = PendingIntent.getBroadcast(
                ctx, 0, intent,
                PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
            )
            val at = System.currentTimeMillis() + 15 * 60 * 1000
            try {
                am.setExactAndAllowWhileIdle(AlarmManager.RTC_WAKEUP, at, pi)
            } catch (e: Exception) {
                // Android 12+: izin alarm eksak bisa belum diberikan; pakai inexact.
                am.setAndAllowWhileIdle(AlarmManager.RTC_WAKEUP, at, pi)
            }
        }
    }
}

/** Gerbang generasi job retry (audit 13): onStopJob membatalkan generasi
 * aktif; worker lama tidak boleh memanggil jobFinished sesudah stop atau
 * sesudah digantikan generasi baru. Murni supaya bisa diuji unit. */
internal class RetryGenerationGate {
    private val generation = java.util.concurrent.atomic.AtomicLong(0L)
    fun begin(): Long = generation.incrementAndGet()
    fun cancel() { generation.incrementAndGet() }
    fun isCurrent(token: Long): Boolean = generation.get() == token
}

/** Keputusan penjadwalan + hasil job retry (audit 13), murni untuk tes. */
internal object RetryJobLogic {
    /** Job yang sudah pending/aktif tidak diganti; permintaan baru
     * digabung (heartbeat-nya disimpan durable di Store). */
    fun shouldScheduleNewJob(hasPendingJob: Boolean): Boolean = !hasPendingJob

    /** Idle saja bukan sukses: sukses hanya bila antrean + buffer kosong
     * dan tidak ada heartbeat pending yang belum diproses. */
    fun isSuccess(queueSize: Int, pendingSize: Int, heartbeatPending: Boolean): Boolean =
        queueSize == 0 && pendingSize == 0 && !heartbeatPending
}

/** Job retry/heartbeat durable (audit 12) + lifecycle aman (audit 13). */
class RetryJobService : JobService() {
    @Volatile private var worker: Thread? = null
    private val gate = RetryGenerationGate()

    override fun onStartJob(params: JobParameters?): Boolean {
        val token = gate.begin()
        val heartbeatParam = params?.extras?.getBoolean(EXTRA_HEARTBEAT, false) == true
        worker = Thread {
            var success = false
            try {
                val store = Store(this)
                val sender = Sender(this)
                if (heartbeatParam) store.setRetryHeartbeatPending(true)
                // Deadline monotonik berbatas; perubahan jam dinding tidak
                // memperpanjang atau memendekkan job.
                val deadline = SystemClock.elapsedRealtime() + 10L * 60L * 1000L
                while (gate.isCurrent(token) && SystemClock.elapsedRealtime() < deadline) {
                    if (store.retryHeartbeatPending()) {
                        var allEnqueued = true
                        store.routes()
                            .filter { it.enabled && it.url.isNotEmpty() && it.secret.isNotEmpty() }
                            .forEach { r ->
                                val payload = JSONObject().apply {
                                    put("type", "heartbeat")
                                    put("device", store.deviceLabel())
                                    put("pkg", "")
                                    put(
                                        "dedupe_key",
                                        "hb-${r.id}-${System.currentTimeMillis() / 900000}"
                                    )
                                    put("title", "")
                                    put("text", "")
                                }
                                if (!sender.enqueueToRoute(payload, r.id)) allEnqueued = false
                            }
                        // Hanya bersihkan flag durable bila semua heartbeat
                        // benar-benar masuk antrean; bila gagal, flag tetap
                        // pending untuk job berikutnya.
                        if (allEnqueued) store.setRetryHeartbeatPending(false)
                    }
                    sender.flushSync()
                    while (gate.isCurrent(token) && !Sender.isFlushIdle() &&
                        SystemClock.elapsedRealtime() < deadline
                    ) {
                        Thread.sleep(250L)
                    }
                    if (!gate.isCurrent(token)) break
                    if (!Sender.isFlushIdle()) break
                    success = RetryJobLogic.isSuccess(
                        store.authoritativeQueue().size,
                        store.pendingAdmissions().size,
                        store.retryHeartbeatPending()
                    )
                    // Heartbeat yang tiba selama pass diproses putaran
                    // berikut; antrean tak kosong sesudah idle = belum
                    // sukses, minta reschedule backoff (bukan sukses palsu).
                    if (success || !store.retryHeartbeatPending()) break
                }
            } catch (e: InterruptedException) {
                success = false
            } catch (e: Exception) {
                success = false
            } finally {
                // Worker yang sudah di-stop/digantikan tidak boleh
                // menyelesaikan job generasi lain.
                if (gate.isCurrent(token)) {
                    jobFinished(params, !success)
                }
            }
        }.apply { start() }
        return true
    }

    override fun onStopJob(params: JobParameters?): Boolean {
        // Pembatalan kooperatif: batalkan generasi + interupsi tunggu.
        // Flush jaringan yang sedang jalan tidak bisa diputus paksa di
        // tengah POST; ia berhenti di batas pass berikutnya dan hasil
        // worker lama dibuang oleh gerbang generasi.
        gate.cancel()
        worker?.interrupt()
        return true
    }

    companion object {
        private const val JOB_ID = 4101
        private const val EXTRA_HEARTBEAT = "heartbeat"

        /** @return true bila job baru terjadwal atau permintaan tergabung
         * ke job yang sudah ada; false bila JobScheduler menolak. */
        fun schedule(ctx: Context, heartbeat: Boolean): Boolean {
            val store = Store(ctx)
            if (heartbeat && !store.setRetryHeartbeatPending(true)) {
                store.logLocal("heartbeat pending gagal disimpan durable")
            }
            val scheduler =
                ctx.getSystemService(Context.JOB_SCHEDULER_SERVICE) as JobScheduler
            if (!RetryJobLogic.shouldScheduleNewJob(scheduler.getPendingJob(JOB_ID) != null)) {
                // Jangan ganti job aktif/pending (penggantian menghentikan
                // job berjalan). Heartbeat sudah durable di Store dan
                // diproses job itu atau job berikutnya.
                return true
            }
            val extras = PersistableBundle().apply {
                putBoolean(EXTRA_HEARTBEAT, heartbeat || store.retryHeartbeatPending())
            }
            val job = JobInfo.Builder(
                JOB_ID,
                ComponentName(ctx, RetryJobService::class.java)
            )
                .setPersisted(true)
                .setRequiredNetworkType(JobInfo.NETWORK_TYPE_ANY)
                .setBackoffCriteria(30_000L, JobInfo.BACKOFF_POLICY_EXPONENTIAL)
                .setExtras(extras)
                .build()
            val result = scheduler.schedule(job)
            if (result != JobScheduler.RESULT_SUCCESS) {
                store.logLocal("penjadwalan job retry ditolak JobScheduler (result=$result)")
                return false
            }
            return true
        }
    }
}
