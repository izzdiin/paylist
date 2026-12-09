package com.netter.paylist

import android.app.Activity
import android.app.AlertDialog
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
 * pencarian, dan filter status.
 *
 * Sumber data lokal yang masih tersimpan: outcome terminal durable,
 * antrean, dan buffer pending. Ini BUKAN semua notifikasi dan bukan
 * jaminan 90 hari. Tombol retry bersifat GLOBAL (semua antrean + rescan
 * semua notifikasi aktif), bukan cocokkan ulang item terpilih; payload
 * terminal tidak disimpan ulang dan outcome terminal dapat menekan
 * replay item terpilih.
 */
class HistoryActivity : Activity() {
    private var filter = "semua"
    private var query = ""
    private var visibleLimit = PAGE_SIZE
    private val expanded = mutableSetOf<String>()
    private var resultsBox: LinearLayout? = null
    private val filterButtons = mutableMapOf<String, Button>()

    companion object { const val PAGE_SIZE = 200 }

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

    internal data class Row(
        val identity: String,
        val status: String,
        val label: String,
        val amount: Long,
        val pkg: String,
        val time: Long,
        val detail: String,
        val canRematch: Boolean,
        val route: String = ""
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
                identity = e.optString("dedupe_key").ifEmpty {
                    "terminal-${e.optString("route")}-${e.optLong("amount")}-${e.optLong("t")}"
                },
                status = status,
                label = label,
                amount = e.optLong("amount"),
                pkg = e.optString("pkg"),
                time = e.optLong("t"),
                detail = e.optString("dedupe_key"),
                canRematch = outcome != "matched",
                route = e.optString("route")
            )
        }
        fun queued(items: List<JSONObject>, source: String) {
            items.forEach { item ->
                val payload = item.optJSONObject("payload") ?: JSONObject()
                if (payload.optString("type") == "heartbeat" ||
                    payload.optString("type") == "test"
                ) return@forEach
                out += Row(
                    identity = payload.optString("dedupe_key")
                    .ifEmpty { item.optString("qkey") },
                    status = "antre",
                    label = "Antre",
                    amount = payload.optLong("amount"),
                    pkg = payload.optString("pkg"),
                    time = payload.optString("notif_time").toLongOrNull() ?: 0L,
                    detail = "$source • ${payload.optString("dedupe_key")}",
                    canRematch = true,
                    route = item.optString("route_id")
                )
            }
        }
        queued(store.authoritativeQueue(), "antrean")
        queued(store.pendingAdmissions(), "buffer pending")
        return HistoryLogic.dedupe(out).sortedByDescending { it.time }
    }

    private fun buildUi() {
        val store = Store(this)
        val teal = Color.rgb(15, 118, 110)
        val dark = Color.rgb(23, 32, 28)
        val gray = Color.rgb(91, 107, 98)
        val bg = Color.rgb(248, 250, 248)
        val line = Color.rgb(221, 227, 221)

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
            text = "Catatan lokal yang masih tersimpan: hasil terminal, antrean, dan buffer pending. Bukan semua notifikasi dan bukan jaminan 90 hari."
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
                    visibleLimit = PAGE_SIZE
                    Handler(Looper.getMainLooper()).postDelayed({
                        if (search.text.toString() == query) renderResults()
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
        filterButtons.clear()
        filters.forEach { (key, label) ->
            filterRow.addView(Button(this).apply {
                filterButtons[key] = this
                text = label
                textSize = 11f
                setTextColor(if (filter == key) Color.rgb(248, 250, 248) else dark)
                setTypeface(typeface, Typeface.BOLD)
                background = GradientDrawable().apply {
                    setColor(if (filter == key) dark else Color.WHITE)
                    cornerRadius = dp(999).toFloat()
                    setStroke(dp(1), if (filter == key) dark else line)
                }
                layoutParams = LinearLayout.LayoutParams(
                    0, LinearLayout.LayoutParams.WRAP_CONTENT, 1f
                ).apply { setMargins(dp(2), 0, dp(2), 0) }
                setOnClickListener {
                    filter = key
                    visibleLimit = PAGE_SIZE
                    refreshFilterStyles()
                    renderResults()
                }
            })
        }
        root.addView(filterRow)

        resultsBox = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL }
        root.addView(resultsBox)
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
        renderResults()
    }

    private fun refreshFilterStyles() {
        val teal = Color.rgb(15, 118, 110)
        filterButtons.forEach { (key, button) ->
            val dark = Color.rgb(23, 32, 28)
            val line = Color.rgb(221, 227, 221)
            button.setTextColor(if (filter == key) Color.rgb(248, 250, 248) else dark)
            button.background = GradientDrawable().apply {
                setColor(if (filter == key) dark else Color.WHITE)
                cornerRadius = dp(999).toFloat()
                setStroke(dp(1), if (filter == key) dark else line)
            }
        }
    }

    /** Render hanya daftar hasil; kolom pencarian tidak dibangun ulang,
     * jadi fokus dan isi input tetap terjaga (audit 13). */
    private fun renderResults() {
        val box = resultsBox ?: return
        box.removeAllViews()
        val teal = Color.rgb(15, 118, 110)
        val dark = Color.rgb(23, 32, 28)
        val gray = Color.rgb(91, 107, 98)
        val line = Color.rgb(221, 227, 221)
        val store = Store(this)
        val all = rows(store)
        val q = query.trim().lowercase(Locale.US)
        val shown = all.filter { row ->
            (filter == "semua" || row.status == filter || (filter == "karantina" && row.status in setOf("belum", "antre"))) &&
                (q.isEmpty() || row.amount.toString().contains(q) ||
                    row.pkg.lowercase(Locale.US).contains(q) ||
                    row.detail.lowercase(Locale.US).contains(q) ||
                    row.label.lowercase(Locale.US).contains(q))
        }
        box.addView(TextView(this).apply {
            text = "Menampilkan ${minOf(visibleLimit, shown.size)} dari ${shown.size} hasil filter (${all.size} catatan lokal)"
            textSize = 12f
            setTextColor(gray)
            setPadding(0, dp(6), 0, dp(10))
        })

        if (shown.isEmpty()) {
            box.addView(TextView(this).apply {
                text = "Tidak ada riwayat yang cocok dengan filter ini."
                textSize = 14f
                setTextColor(gray)
            })
        }

        val money = NumberFormat.getIntegerInstance(Locale("id", "ID"))
        val fmt = SimpleDateFormat("dd MMM yyyy HH:mm", Locale("id", "ID"))
        HistoryLogic.page(shown, visibleLimit).forEach { row ->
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
                textSize = 10.5f
                setTypeface(typeface, Typeface.BOLD)
                setPadding(dp(7), dp(4), dp(7), dp(4))
                // Badge lunak persis mockup: ok/warn/quar.
                when (row.status) {
                    "cocok" -> { setTextColor(Color.rgb(22, 101, 52))
                        background = GradientDrawable().apply {
                            setColor(Color.rgb(220, 252, 231)); cornerRadius = dp(999).toFloat() } }
                    "ambigu" -> { setTextColor(Color.rgb(146, 64, 14))
                        background = GradientDrawable().apply {
                            setColor(Color.rgb(254, 243, 199)); cornerRadius = dp(999).toFloat() } }
                    else -> { setTextColor(Color.rgb(153, 27, 27))
                        background = GradientDrawable().apply {
                            setColor(Color.rgb(254, 226, 226)); cornerRadius = dp(999).toFloat() } }
                }
            })
            card.addView(head)
            val rowKey = row.detail + row.time
            card.setOnClickListener {
                if (expanded.contains(rowKey)) expanded.remove(rowKey) else expanded.add(rowKey)
                renderResults()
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
                    text = "Coba kirim ulang semua antrean…"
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
                        AlertDialog.Builder(this@HistoryActivity)
                            .setTitle("Kirim ulang semua antrean?")
                            .setMessage(
                                "Ini retry GLOBAL, bukan cocokkan ulang item ini saja. " +
                                    "Semua item antrean/buffer akan dicoba kirim dan semua " +
                                    "notifikasi aktif dipindai ulang. Item yang sudah terminal " +
                                    "dapat tetap ditekan oleh catatan terminalnya."
                            )
                            .setNegativeButton("Batal", null)
                            .setPositiveButton("Kirim ulang semua") { _, _ ->
                                RetryJobService.schedule(this@HistoryActivity, heartbeat = false)
                                Sender(this@HistoryActivity).flush()
                                sendBroadcast(
                                    Intent(PaylistListenerService.ACTION_RESCAN)
                                        .setPackage(packageName)
                                )
                                store.logLocal("retry global diminta dari Riwayat")
                                Handler(Looper.getMainLooper()).postDelayed({ renderResults() }, 2500)
                            }
                            .show()
                    }
                })
            }
            box.addView(card)
        }
        if (shown.size > visibleLimit) {
            box.addView(Button(this).apply {
                text = "Tampilkan ${PAGE_SIZE} berikutnya"
                setOnClickListener {
                    visibleLimit += PAGE_SIZE
                    renderResults()
                }
            })
        }
    }
}

/** Logika murni Riwayat (audit 13): dedupe identitas stabil dan paging
 * eksplisit, supaya bisa diuji unit tanpa Activity. */
internal object HistoryLogic {
    fun <T> dedupeByIdentity(rows: List<T>, identity: (T) -> String): List<T> {
        val seen = mutableSetOf<String>()
        return rows.filter { row ->
            val id = identity(row)
            id.isEmpty() || seen.add(id)
        }
    }

    fun dedupe(rows: List<HistoryActivity.Row>): List<HistoryActivity.Row> =
        // Audit 14: catatan terminal tidak boleh menyembunyikan pekerjaan
        // antre/buffer yang masih unresolved dengan identitas sama.
        // Salinan antrean vs buffer (keduanya "antre") tetap didedupe.
        dedupeByIdentity(rows) {
            if (it.identity.isEmpty()) ""
            else if (it.status == "antre") it.identity + "|pending|" + it.route
            else it.identity + "|terminal"
        }

    fun <T> page(rows: List<T>, limit: Int): List<T> =
        rows.take(limit.coerceAtLeast(0))
}
