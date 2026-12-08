package com.netter.paylist

import android.app.Activity
import android.content.Intent
import android.graphics.Color
import android.graphics.Typeface
import android.graphics.drawable.GradientDrawable
import android.os.Bundle
import android.os.Handler
import android.os.Looper
import android.text.Editable
import android.text.TextWatcher
import android.view.Gravity
import android.widget.Button
import android.widget.EditText
import android.widget.LinearLayout
import android.widget.ScrollView
import android.widget.TextView
import org.json.JSONObject
import java.text.NumberFormat
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale

/**
 * Opsi A: layar Riwayat khusus dengan ikon permanen di bar bawah,
 * pencarian, filter status, dan tombol Cocokkan ulang.
 *
 * Sumber data lokal: outcome terminal durable, antrean, dan buffer
 * pending. Payload pembayaran terminal tidak disimpan ulang di outcome,
 * jadi Cocokkan ulang bekerja dengan mem-flush antrean/buffer lewat job
 * durable dan memindai ulang notifikasi aktif yang masih tersedia.
 */
class HistoryActivity : Activity() {
    private var filter = "semua"
    private var query = ""
    private val expanded = mutableSetOf<String>()

    private fun dp(v: Int) = (v * resources.displayMetrics.density).toInt()

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        filter = intent.getStringExtra("filter") ?: "semua"
        buildUi()
    }

    override fun onResume() {
        super.onResume()
        buildUi()
    }

    private data class Row(
        val status: String,
        val label: String,
        val amount: Long,
        val pkg: String,
        val time: Long,
        val detail: String,
        val canRematch: Boolean
    )

    private fun rows(store: Store): List<Row> {
        val out = mutableListOf<Row>()
        store.terminalOutcomes().forEach { e ->
            val outcome = e.optString("outcome")
            val status = when (outcome) {
                "matched" -> "cocok"
                "ambiguous" -> "ambigu"
                else -> "belum"
            }
            val label = when (outcome) {
                "matched" -> "Cocok"
                "ambiguous" -> "Ambigu"
                else -> "Belum cocok"
            }
            out += Row(
                status = status,
                label = label,
                amount = e.optLong("amount"),
                pkg = e.optString("pkg"),
                time = e.optLong("t"),
                detail = e.optString("dedupe_key"),
                canRematch = outcome != "matched"
            )
        }
        fun queued(items: List<JSONObject>, source: String) {
            items.forEach { item ->
                val payload = item.optJSONObject("payload") ?: JSONObject()
                if (payload.optString("type") == "heartbeat" ||
                    payload.optString("type") == "test"
                ) return@forEach
                out += Row(
                    status = "antre",
                    label = "Antre",
                    amount = payload.optLong("amount"),
                    pkg = payload.optString("pkg"),
                    time = payload.optString("notif_time").toLongOrNull() ?: 0L,
                    detail = "$source • ${payload.optString("dedupe_key")}",
                    canRematch = true
                )
            }
        }
        queued(store.authoritativeQueue(), "antrean")
        queued(store.pendingAdmissions(), "buffer pending")
        return out.sortedByDescending { it.time }
    }

    private fun buildUi() {
        val store = Store(this)
        val teal = Color.rgb(0, 131, 116)
        val dark = Color.rgb(23, 42, 40)
        val gray = Color.rgb(91, 107, 104)
        val bg = Color.rgb(244, 246, 245)
        val line = Color.rgb(214, 224, 221)

        val root = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            setBackgroundColor(bg)
            setPadding(dp(16), dp(18), dp(16), dp(20))
        }
        root.addView(TextView(this).apply {
            text = "Riwayat"
            textSize = 26f
            setTextColor(dark)
            setTypeface(typeface, Typeface.BOLD)
        })
        root.addView(TextView(this).apply {
            text = "90 hari terakhir\nSemua notifikasi yang ditangkap listener, termasuk yang gagal cocok."
            textSize = 13f
            setTextColor(gray)
            setPadding(0, dp(2), 0, dp(12))
        })

        val search = EditText(this).apply {
            hint = "Cari nominal, paket, atau identitas"
            setText(query)
            setSelection(text.length)
            textSize = 15f
            background = GradientDrawable().apply {
                setColor(Color.WHITE)
                cornerRadius = dp(10).toFloat()
                setStroke(dp(1), line)
            }
            setPadding(dp(12), dp(10), dp(12), dp(10))
        }
        search.addTextChangedListener(object : TextWatcher {
            override fun afterTextChanged(s: Editable?) {
                val next = s?.toString().orEmpty()
                if (next != query) {
                    query = next
                    Handler(Looper.getMainLooper()).postDelayed({
                        if (search.text.toString() == query) buildUi()
                    }, 350)
                }
            }
            override fun beforeTextChanged(s: CharSequence?, a: Int, b: Int, c: Int) {}
            override fun onTextChanged(s: CharSequence?, a: Int, b: Int, c: Int) {}
        })
        root.addView(search)

        val filters = listOf(
            "semua" to "Semua",
            "cocok" to "Cocok",
            "ambigu" to "Ambigu",
            "karantina" to "Karantina"
        )
        val filterRow = LinearLayout(this).apply {
            orientation = LinearLayout.HORIZONTAL
            setPadding(0, dp(10), 0, dp(4))
        }
        filters.forEach { (key, label) ->
            filterRow.addView(Button(this).apply {
                text = label
                textSize = 11f
                setTextColor(if (filter == key) Color.WHITE else teal)
                background = GradientDrawable().apply {
                    setColor(if (filter == key) teal else Color.WHITE)
                    cornerRadius = dp(16).toFloat()
                    setStroke(dp(1), teal)
                }
                layoutParams = LinearLayout.LayoutParams(
                    0, LinearLayout.LayoutParams.WRAP_CONTENT, 1f
                ).apply { setMargins(dp(2), 0, dp(2), 0) }
                setOnClickListener {
                    filter = key
                    buildUi()
                }
            })
        }
        root.addView(filterRow)

        val all = rows(store)
        val q = query.trim().lowercase(Locale.US)
        val shown = all.filter { row ->
            (filter == "semua" || row.status == filter || (filter == "karantina" && row.status in setOf("belum", "antre"))) &&
                (q.isEmpty() || row.amount.toString().contains(q) ||
                    row.pkg.lowercase(Locale.US).contains(q) ||
                    row.detail.lowercase(Locale.US).contains(q) ||
                    row.label.lowercase(Locale.US).contains(q))
        }
        root.addView(TextView(this).apply {
            text = "${shown.size} dari ${all.size} riwayat"
            textSize = 12f
            setTextColor(gray)
            setPadding(0, dp(6), 0, dp(10))
        })

        if (shown.isEmpty()) {
            root.addView(TextView(this).apply {
                text = "Tidak ada riwayat yang cocok dengan filter ini."
                textSize = 14f
                setTextColor(gray)
            })
        }

        val money = NumberFormat.getIntegerInstance(Locale("id", "ID"))
        val fmt = SimpleDateFormat("dd MMM yyyy HH:mm", Locale("id", "ID"))
        shown.take(200).forEach { row ->
            val card = LinearLayout(this).apply {
                orientation = LinearLayout.VERTICAL
                setPadding(dp(14), dp(12), dp(14), dp(12))
                background = GradientDrawable().apply {
                    setColor(Color.WHITE)
                    cornerRadius = dp(12).toFloat()
                    setStroke(dp(1), line)
                }
                layoutParams = LinearLayout.LayoutParams(
                    LinearLayout.LayoutParams.MATCH_PARENT,
                    LinearLayout.LayoutParams.WRAP_CONTENT
                ).apply { setMargins(0, 0, 0, dp(10)) }
            }
            val head = LinearLayout(this).apply {
                orientation = LinearLayout.HORIZONTAL
                gravity = Gravity.CENTER_VERTICAL
            }
            head.addView(TextView(this).apply {
                text = if (row.amount > 0) "Rp${money.format(row.amount)}" else "Tanpa nominal"
                textSize = 16f
                setTextColor(dark)
                setTypeface(typeface, Typeface.BOLD)
                layoutParams = LinearLayout.LayoutParams(
                    0, LinearLayout.LayoutParams.WRAP_CONTENT, 1f
                )
            })
            head.addView(TextView(this).apply {
                text = row.label.uppercase(Locale.US)
                textSize = 11f
                setTextColor(Color.WHITE)
                setTypeface(typeface, Typeface.BOLD)
                setPadding(dp(8), dp(3), dp(8), dp(3))
                background = GradientDrawable().apply {
                    setColor(
                        when (row.status) {
                            "cocok" -> teal
                            "ambigu" -> Color.rgb(180, 83, 9)
                            "antre" -> Color.rgb(37, 99, 235)
                            else -> Color.rgb(185, 28, 28)
                        }
                    )
                    cornerRadius = dp(9).toFloat()
                }
            })
            card.addView(head)
            val rowKey = row.detail + row.time
            card.setOnClickListener {
                if (expanded.contains(rowKey)) expanded.remove(rowKey) else expanded.add(rowKey)
                buildUi()
            }
            card.addView(TextView(this).apply {
                val whenText = if (row.time > 0) fmt.format(Date(row.time)) else "waktu tidak tercatat"
                text = if (expanded.contains(rowKey)) {
                    "$whenText\n${row.pkg}\n${row.detail}\nKetuk lagi untuk menutup detail."
                } else {
                    "$whenText • ${row.pkg}\nKetuk untuk detail"
                }
                textSize = 12f
                setTextColor(gray)
                setPadding(0, dp(6), 0, 0)
            })
            if (row.canRematch && expanded.contains(row.detail + row.time)) {
                card.addView(Button(this).apply {
                    text = "Cocokkan ulang…"
                    textSize = 13f
                    setTextColor(Color.WHITE)
                    setTypeface(typeface, Typeface.BOLD)
                    background = GradientDrawable().apply {
                        setColor(teal)
                        cornerRadius = dp(9).toFloat()
                    }
                    layoutParams = LinearLayout.LayoutParams(
                        LinearLayout.LayoutParams.MATCH_PARENT,
                        LinearLayout.LayoutParams.WRAP_CONTENT
                    ).apply { setMargins(0, dp(10), 0, 0) }
                    setOnClickListener {
                        RetryJobService.schedule(this@HistoryActivity, heartbeat = false)
                        Sender(this@HistoryActivity).flush()
                        sendBroadcast(
                            Intent(PaylistListenerService.ACTION_RESCAN)
                                .setPackage(packageName)
                        )
                        store.logLocal("cocokkan ulang diminta dari Riwayat")
                        Handler(Looper.getMainLooper()).postDelayed({ buildUi() }, 2500)
                    }
                })
            }
            root.addView(card)
        }

        val shell = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            setBackgroundColor(bg)
        }
        shell.addView(ScrollView(this).apply {
            setBackgroundColor(bg)
            addView(root)
            layoutParams = LinearLayout.LayoutParams(
                LinearLayout.LayoutParams.MATCH_PARENT, 0, 1f
            )
        })
        shell.addView(bottomBar(this, selected = if (filter == "karantina") "karantina" else "riwayat"))
        setContentView(shell)
    }
}
