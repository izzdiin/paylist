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
        private val TEAL = Color.rgb(15, 118, 110)     // mockup #0f766e
        private val TEAL_DARK = Color.rgb(11, 79, 74)  // mockup #0b4f4a
        private val DARK = Color.rgb(23, 32, 28)       // mockup #17201c
        private val GRAY = Color.rgb(91, 107, 98)      // mockup #5b6b62
        private val BG = Color.rgb(248, 250, 248)      // mockup #f8faf8
        private val LINE = Color.rgb(221, 227, 221)    // mockup #dde3dd
        private val RED = Color.rgb(185, 28, 28)
    }

    private var mainScroll: ScrollView? = null
    private var settingsAnchor: android.view.View? = null

    /** Setelan di bar bawah menggulir ke kartu status/rute (audit 15),
     * bukan no-op saat sudah di Beranda. */
    fun scrollToSettings() {
        val sv = mainScroll ?: return
        val anchor = settingsAnchor ?: return
        sv.post { sv.smoothScrollTo(0, anchor.top) }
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
            setColor(Color.rgb(230, 244, 241))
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

        // Appbar + sapaan + ringkasan persis mockup Opsi A.
        val appbar = LinearLayout(this).apply {
            orientation = LinearLayout.HORIZONTAL
            gravity = Gravity.CENTER_VERTICAL
            setBackgroundColor(TEAL_DARK)
            setPadding(dp(14), dp(12), dp(14), dp(12))
            layoutParams = LinearLayout.LayoutParams(
                LinearLayout.LayoutParams.MATCH_PARENT,
                LinearLayout.LayoutParams.WRAP_CONTENT
            ).apply { setMargins(-dp(16), -dp(18), -dp(16), dp(14)) }
        }
        appbar.addView(TextView(this).apply {
            text = "✓ Paylist"
            textSize = 16f
            setTextColor(Color.WHITE)
            setTypeface(typeface, Typeface.BOLD)
            layoutParams = LinearLayout.LayoutParams(
                0, LinearLayout.LayoutParams.WRAP_CONTENT, 1f
            )
        })
        appbar.addView(TextView(this).apply {
            text = if (store.listenerConnected() && !store.listenerNeedsRebind())
                "Listener tercatat aktif (heuristik)" else "Listener perlu cek"
            textSize = 12f
            setTextColor(Color.WHITE)
        })
        root.addView(appbar)
        val hour = java.util.Calendar.getInstance().get(java.util.Calendar.HOUR_OF_DAY)
        val greeting = when (hour) {
            in 4..10 -> "Selamat pagi,"
            in 11..14 -> "Selamat siang,"
            in 15..18 -> "Selamat sore,"
            else -> "Selamat malam,"
        }
        root.addView(TextView(this).apply {
            text = "$greeting\nOperator Paylist"
            textSize = 22f
            setTextColor(DARK)
            setTypeface(typeface, Typeface.BOLD)
            setPadding(0, 0, 0, dp(12))
        })
        val dayStart = java.util.Calendar.getInstance().apply {
            set(java.util.Calendar.HOUR_OF_DAY, 0)
            set(java.util.Calendar.MINUTE, 0)
            set(java.util.Calendar.SECOND, 0)
            set(java.util.Calendar.MILLISECOND, 0)
        }.timeInMillis
        val outcomes = store.terminalOutcomes().filter { it.optLong("t") >= dayStart }
        val queuedPayments = store.authoritativeQueue().count {
            val t = it.optJSONObject("payload")?.optString("type")
            t != "heartbeat" && t != "test"
        }
        val statCard = cardLayout()
        statCard.addView(TextView(this).apply {
            text = "Ringkasan hari ini"
            textSize = 13f
            setTextColor(DARK)
            setTypeface(typeface, Typeface.BOLD)
            setPadding(0, 0, 0, dp(8))
        })
        val statsRow = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL }
        listOf(
            outcomes.size.toString() to "Notif",
            outcomes.count { it.optString("outcome") == "matched" }.toString() to "Cocok",
            outcomes.count { it.optString("outcome") == "ambiguous" }.toString() to "Ambigu",
            (outcomes.count { it.optString("outcome") != "matched" &&
                it.optString("outcome") != "ambiguous" } + queuedPayments).toString() to "Karantina"
        ).forEach { (num, label) ->
            statsRow.addView(LinearLayout(this).apply {
                orientation = LinearLayout.VERTICAL
                gravity = Gravity.CENTER
                background = GradientDrawable().apply {
                    setColor(BG); cornerRadius = dp(10).toFloat()
                }
                setPadding(dp(2), dp(8), dp(2), dp(8))
                layoutParams = LinearLayout.LayoutParams(
                    0, LinearLayout.LayoutParams.WRAP_CONTENT, 1f
                ).apply { setMargins(dp(3), 0, dp(3), 0) }
                addView(TextView(this@MainActivity).apply {
                    text = num; textSize = 16f; setTextColor(DARK)
                    setTypeface(typeface, Typeface.BOLD); gravity = Gravity.CENTER
                })
                addView(TextView(this@MainActivity).apply {
                    text = label; textSize = 10.5f; setTextColor(GRAY)
                    setTypeface(typeface, Typeface.BOLD); gravity = Gravity.CENTER
                })
            })
        }
        statCard.addView(statsRow)
        root.addView(statCard)
        val latestHead = LinearLayout(this).apply {
            orientation = LinearLayout.HORIZONTAL
            gravity = Gravity.CENTER_VERTICAL
            setPadding(0, dp(2), 0, dp(8))
        }
        latestHead.addView(TextView(this).apply {
            text = "Terakhir masuk"
            textSize = 14f; setTextColor(DARK)
            setTypeface(typeface, Typeface.BOLD)
            layoutParams = LinearLayout.LayoutParams(
                0, LinearLayout.LayoutParams.WRAP_CONTENT, 1f
            )
        })
        latestHead.addView(TextView(this).apply {
            text = "Lihat semua →"
            textSize = 12.5f; setTextColor(TEAL)
            setTypeface(typeface, Typeface.BOLD)
            setOnClickListener {
                startActivity(Intent(this@MainActivity, HistoryActivity::class.java))
            }
        })
        root.addView(latestHead)
        val moneyFmt = java.text.NumberFormat.getIntegerInstance(java.util.Locale("id", "ID"))
        outcomes.sortedByDescending { it.optLong("t") }.take(2).forEach { e ->
            val outcome = e.optString("outcome")
            val card = cardLayout()
            val row = LinearLayout(this).apply {
                orientation = LinearLayout.HORIZONTAL
                gravity = Gravity.CENTER_VERTICAL
            }
            row.addView(TextView(this).apply {
                text = e.optString("pkg").substringAfterLast('.').take(2).uppercase()
                    .ifEmpty { "QR" }
                textSize = 12f; setTextColor(TEAL_DARK)
                setTypeface(typeface, Typeface.BOLD); gravity = Gravity.CENTER
                background = GradientDrawable().apply {
                    setColor(Color.rgb(230, 244, 241)); cornerRadius = dp(10).toFloat()
                }
                layoutParams = LinearLayout.LayoutParams(dp(40), dp(40))
                    .apply { setMargins(0, 0, dp(10), 0) }
            })
            row.addView(TextView(this).apply {
                val amt = e.optLong("amount")
                text = "${e.optString("pkg")}" +
                    (if (amt > 0) " — Rp${moneyFmt.format(amt)}" else "")
                textSize = 13.5f; setTextColor(DARK)
                layoutParams = LinearLayout.LayoutParams(
                    0, LinearLayout.LayoutParams.WRAP_CONTENT, 1f
                )
            })
            row.addView(TextView(this).apply {
                text = when (outcome) {
                    "matched" -> "COCOK"; "ambiguous" -> "AMBIGU"; else -> "DITAHAN"
                }
                textSize = 10.5f
                setTypeface(typeface, Typeface.BOLD)
                setPadding(dp(7), dp(4), dp(7), dp(4))
                when (outcome) {
                    "matched" -> { setTextColor(Color.rgb(22, 101, 52))
                        background = GradientDrawable().apply {
                            setColor(Color.rgb(220, 252, 231)); cornerRadius = dp(999).toFloat() } }
                    "ambiguous" -> { setTextColor(Color.rgb(146, 64, 14))
                        background = GradientDrawable().apply {
                            setColor(Color.rgb(254, 243, 199)); cornerRadius = dp(999).toFloat() } }
                    else -> { setTextColor(Color.rgb(153, 27, 27))
                        background = GradientDrawable().apply {
                            setColor(Color.rgb(254, 226, 226)); cornerRadius = dp(999).toFloat() } }
                }
            })
            card.addView(row)
            root.addView(card)
        }

        // --- Kartu status ---
        val statusCard = cardLayout()
        settingsAnchor = statusCard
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
        val scroll = ScrollView(this).apply {
            setBackgroundColor(BG)
            addView(root)
            layoutParams = LinearLayout.LayoutParams(
                LinearLayout.LayoutParams.MATCH_PARENT, 0, 1f
            )
        }
        mainScroll = scroll
        shell.addView(scroll)
        shell.addView(bottomBar(this, selected = "beranda"))
        setContentView(shell)
        if (intent?.getStringExtra("section") == "setelan") scrollToSettings()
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
            setTextColor(if (isSelected) Color.rgb(15, 118, 110) else Color.rgb(91, 107, 98))
            setTypeface(typeface, if (isSelected) Typeface.BOLD else Typeface.NORMAL)
            background = GradientDrawable().apply {
                setColor(if (isSelected) Color.rgb(230, 244, 241) else Color.WHITE)
                cornerRadius = dp(11).toFloat()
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
        if (activity is MainActivity) {
            activity.scrollToSettings()
        } else {
            activity.startActivity(
                Intent(activity, MainActivity::class.java)
                    .putExtra("section", "setelan")
            )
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

/** Gerbang generasi job retry (audit 13/14): onStopJob membatalkan
 * generasi aktif; worker lama tidak boleh menyelesaikan job sesudah stop. */
internal class RetryGenerationGate {
    private val generation = java.util.concurrent.atomic.AtomicLong(0L)
    fun begin(): Long = generation.incrementAndGet()
    fun cancel() { generation.incrementAndGet() }
    fun isCurrent(token: Long): Boolean = generation.get() == token
}

/** Keputusan penjadwalan + hasil job retry (audit 13/14), murni untuk tes. */
internal object RetryJobLogic {
    fun shouldScheduleNewJob(hasPendingJob: Boolean): Boolean = !hasPendingJob

    /** Sukses hanya bila tidak ada pekerjaan tersisa di antrean, buffer,
     * memori volatile, indikator volatile, kegagalan durable, maupun
     * heartbeat pending. Idle saja bukan sukses (audit 13/14). */
    fun isSuccess(
        queueSize: Int,
        pendingSize: Int,
        heartbeatPending: Boolean,
        volatileCount: Int = 0,
        memoryPendingCount: Int = 0,
        durableFailure: Boolean = false
    ): Boolean =
        queueSize == 0 && pendingSize == 0 && !heartbeatPending &&
            volatileCount == 0 && memoryPendingCount == 0 && !durableFailure

    /** Marker volatile saja = perlu rekonsiliasi operator, bukan pekerjaan
     * retryable: jangan reschedule tanpa akhir karenanya (audit 15). */
    fun shouldReschedule(
        queueSize: Int,
        pendingSize: Int,
        heartbeatPending: Boolean,
        memoryPendingCount: Int = 0,
        durableFailure: Boolean = false
    ): Boolean =
        queueSize > 0 || pendingSize > 0 || heartbeatPending ||
            memoryPendingCount > 0 || durableFailure

    /** D13/Audit29: item terkarantina transien maupun evidence hold
     * immutable tidak dihitung sebagai pekerjaan retryable — antrean
     * yang isinya hanya item tersebut tidak reschedule tanpa akhir
     * (bounded, tanpa self-trigger loop) dan tidak memblokir item
     * eligible lain. Evidence hold dicek eksplisit, bukan hanya
     * lewat quarantined, supaya hold tetap tertahan walau tanda
     * karantina suatu saat tidak ada. */
    fun eligibleQueueSize(queue: List<JSONObject>): Int =
        queue.count {
            !it.optBoolean("quarantined", false) &&
                !it.optBoolean("evidence_hold", false)
        }
}

/** Job retry/heartbeat durable + lifecycle/concurrency aman (audit 12-14).
 * Penjadwalan, stop, dan penyelesaian diserialisasi satu lock statis;
 * penyelesaian dimarshal ke main looper dan generasi/params dicek ulang
 * di sana di dalam lock yang sama dengan onStopJob. */
class RetryJobService : JobService() {
    override fun onStartJob(params: JobParameters?): Boolean {
        val token = synchronized(SCHEDULE_LOCK) {
            activeParams = params
            gate.begin()
        }
        val heartbeatParam = params?.extras?.getBoolean(EXTRA_HEARTBEAT, false) == true
        val t = Thread {
            var success = false
            try {
                val store = Store(this)
                val sender = Sender(this)
                // Recovery produksi (audit 16): pulihkan snapshot durable
                // + putar niat request yang gagal sebelum pass apa pun.
                var heartbeatPersistFailed = !store.recoverHeartbeatDurable()
                if (heartbeatPersistFailed) {
                    store.logLocal("recovery heartbeat gagal; job tidak boleh sukses")
                }
                if (heartbeatParam && store.requestRetryHeartbeat() == null) {
                    heartbeatPersistFailed = true
                    store.logLocal("request heartbeat gagal disimpan durable")
                }
                var heartbeatPasses = 0
                val deadline = SystemClock.elapsedRealtime() + 10L * 60L * 1000L
                while (gate.isCurrent(token) && SystemClock.elapsedRealtime() < deadline) {
                    val requestVersion = store.retryHeartbeatRequestVersion()
                    if (requestVersion > store.retryHeartbeatAckVersion()) {
                        heartbeatPasses++
                        var allEnqueued = true
                        for (r in store.routes()
                            .filter { it.enabled && it.url.isNotEmpty() && it.secret.isNotEmpty() }) {
                            // Batas rute: worker yang sudah di-stop tidak
                            // boleh enqueue heartbeat berikutnya.
                            if (!gate.isCurrent(token)) { allEnqueued = false; break }
                            val payload = JSONObject().apply {
                                put("type", "heartbeat")
                                put("device", store.deviceLabel())
                                put("pkg", "")
                                put("dedupe_key", "hb-${r.id}-${System.currentTimeMillis() / 900000}")
                                put("title", "")
                                put("text", "")
                            }
                            if (!sender.enqueueToRoute(payload, r.id)) allEnqueued = false
                        }
                        if (allEnqueued && gate.isCurrent(token)) {
                            if (!store.ackRetryHeartbeat(requestVersion)) {
                                store.logLocal("ack heartbeat gagal disimpan durable")
                            }
                        }
                    }
                    if (!gate.isCurrent(token)) break
                    sender.flushSync()
                    while (gate.isCurrent(token) && !Sender.isFlushIdle() &&
                        SystemClock.elapsedRealtime() < deadline
                    ) {
                        Thread.sleep(250L)
                    }
                    if (!gate.isCurrent(token) || !Sender.isFlushIdle()) break
                    success = !heartbeatPersistFailed && RetryJobLogic.isSuccess(
                        RetryJobLogic.eligibleQueueSize(store.authoritativeQueue()),
                        store.pendingAdmissions().size,
                        store.retryHeartbeatPending(),
                        store.volatileCount(),
                        Sender.pendingMemoryCount(),
                        Store.lastQueueSaveFailed || Store.heartbeatDurableFailure || Store.heartbeatRequestIntent
                    )
                    if (success || !store.retryHeartbeatPending()) break
                    // Batas pass + backoff: storage gagal persisten tidak
                    // boleh memutar enqueue/flush rapat selama 10 menit.
                    if (heartbeatPasses >= 3) break
                    Thread.sleep(1000L shl (heartbeatPasses - 1).coerceIn(0, 2))
                }
            } catch (e: InterruptedException) {
                success = false
            } catch (e: Exception) {
                success = false
            } finally {
                // Marshal penyelesaian ke main looper; cek generasi +
                // params + snapshot akhir di dalam lock yang sama dengan
                // onStopJob/schedule, supaya request yang tiba sesudah
                // snapshot sukses tidak hilang (reschedule diminta).
                Handler(Looper.getMainLooper()).post {
                    synchronized(SCHEDULE_LOCK) {
                        if (gate.isCurrent(token) && activeParams === params) {
                            val store = Store(this)
                            val finalSuccess = success && RetryJobLogic.isSuccess(
                                RetryJobLogic.eligibleQueueSize(store.authoritativeQueue()),
                                store.pendingAdmissions().size,
                                store.retryHeartbeatPending(),
                                store.volatileCount(),
                                Sender.pendingMemoryCount(),
                                Store.lastQueueSaveFailed || Store.heartbeatDurableFailure || Store.heartbeatRequestIntent
                            )
                            val reschedule = !finalSuccess && RetryJobLogic.shouldReschedule(
                                RetryJobLogic.eligibleQueueSize(store.authoritativeQueue()),
                                store.pendingAdmissions().size,
                                store.retryHeartbeatPending(),
                                Sender.pendingMemoryCount(),
                                Store.lastQueueSaveFailed || Store.heartbeatDurableFailure || Store.heartbeatRequestIntent
                            )
                            activeParams = null
                            jobFinished(params, reschedule)
                        }
                    }
                }
            }
        }
        synchronized(SCHEDULE_LOCK) { worker = t }
        t.start()
        return true
    }

    override fun onStopJob(params: JobParameters?): Boolean {
        synchronized(SCHEDULE_LOCK) {
            gate.cancel()
            if (activeParams === params) activeParams = null
            worker?.interrupt()
        }
        return true
    }

    companion object {
        private const val JOB_ID = 4101
        private const val EXTRA_HEARTBEAT = "heartbeat"
        private val SCHEDULE_LOCK = Any()
        private val gate = RetryGenerationGate()
        @Volatile private var worker: Thread? = null
        @Volatile private var activeParams: JobParameters? = null

        /** @return true bila job baru terjadwal atau permintaan tergabung
         * ke job yang sudah ada DAN request heartbeat durable tersimpan;
         * false bila persist gagal atau JobScheduler menolak. Seluruh
         * cek-pending-lalu-schedule diserialisasi antar pemanggil. */
        fun schedule(ctx: Context, heartbeat: Boolean): Boolean =
            synchronized(SCHEDULE_LOCK) {
                val store = Store(ctx)
                var persistFailed = false
                if (heartbeat && store.requestRetryHeartbeat() == null) {
                    // Jangan berhenti sebelum menjadwalkan: job itulah yang
                    // menjalankan recovery + memutar niat request (audit 16).
                    persistFailed = true
                    store.logLocal("request heartbeat gagal disimpan durable; job recovery tetap dijadwalkan")
                }
                val scheduler =
                    ctx.getSystemService(Context.JOB_SCHEDULER_SERVICE) as JobScheduler
                if (!RetryJobLogic.shouldScheduleNewJob(scheduler.getPendingJob(JOB_ID) != null)) {
                    // Audit 17: coalesced bukan sukses bila persist gagal;
                    // job yang ada tetap menjalankan recovery.
                    return@synchronized !persistFailed
                }
                val extras = PersistableBundle().apply {
                    putBoolean(EXTRA_HEARTBEAT, heartbeat || persistFailed || store.retryHeartbeatPending())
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
                    return@synchronized false
                }
                true
            }
    }
}
