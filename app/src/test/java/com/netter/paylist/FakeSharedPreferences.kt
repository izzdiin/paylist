package com.netter.paylist

import android.content.SharedPreferences

/**
 * SharedPreferences palsu untuk tes deterministik (audit 08, MVP-01).
 *
 * Model penyimpanan dua lapis (meniru platform):
 * - `data` = peta memori (yang dibaca getString). commit() SELALU menerapkan
 *   perubahan ke memori walau gagal — persis perilaku SharedPreferences
 *   Android (commit gagal tetap mengubah memori).
 * - `diskData` = keadaan durable ("disk"). commit() hanya menulis ke disk
 *   bila berhasil; bila commitShouldFail, disk TIDAK berubah.
 * - apply() menerapkan ke memori dan, secara deterministik, ke disk hanya
 *   untuk kunci yang tidak sedang dibuat gagal. commitShouldFail memodelkan
 *   kegagalan storage total: tulis disk apply() juga gagal, jadi log/status
 *   yang hanya memakai apply() ikut hilang saat restart.
 * - simulateRestart() mengembalikan peta memori ke keadaan disk (simulasi
 *   proses mati + restart: yang hanya di memori hilang).
 *
 * Model ini tetap BUKAN semantik persistensi Android utuh (whole-file,
 * antrean tulis async, crash di tengah tulis) — hanya model kegagalan
 * commit/apply yang deterministik untuk tes JVM.
 */
class FakeSharedPreferences : SharedPreferences {
    /** Bila true, SEMUA commit() gagal dan tulis disk apply() juga gagal. */
    var commitShouldFail: Boolean = false

    /** Kunci yang commit-nya dibuat gagal (kontrol halus per kunci). */
    var failKeys: Set<String> = emptySet()

    private val data = mutableMapOf<String, Any?>()
    private val diskData = mutableMapOf<String, Any?>()

    /** Kembalikan peta memori ke keadaan disk (simulasi restart proses). */
    fun simulateRestart() {
        data.clear()
        data.putAll(diskData)
    }

    override fun getAll(): Map<String, *> = data.toMap()

    @Suppress("UNCHECKED_CAST")
    override fun getString(key: String?, defValue: String?): String? {
        if (key == null) return defValue
        return (data[key] as? String) ?: defValue
    }

    @Suppress("UNCHECKED_CAST")
    override fun getStringSet(key: String?, defValues: Set<String>?): Set<String>? {
        if (key == null) return defValues
        return (data[key] as? Set<String>) ?: defValues
    }

    override fun getInt(key: String?, defValue: Int): Int {
        if (key == null) return defValue
        return (data[key] as? Int) ?: defValue
    }

    override fun getLong(key: String?, defValue: Long): Long {
        if (key == null) return defValue
        return (data[key] as? Long) ?: defValue
    }

    override fun getFloat(key: String?, defValue: Float): Float {
        if (key == null) return defValue
        return (data[key] as? Float) ?: defValue
    }

    override fun getBoolean(key: String?, defValue: Boolean): Boolean {
        if (key == null) return defValue
        return (data[key] as? Boolean) ?: defValue
    }

    override fun contains(key: String?): Boolean = key != null && data.containsKey(key)

    override fun edit(): SharedPreferences.Editor = FakeEditor()

    override fun registerOnSharedPreferenceChangeListener(
        listener: SharedPreferences.OnSharedPreferenceChangeListener?
    ) {
    }

    override fun unregisterOnSharedPreferenceChangeListener(
        listener: SharedPreferences.OnSharedPreferenceChangeListener?
    ) {
    }

    private inner class FakeEditor : SharedPreferences.Editor {
        private val pending = mutableMapOf<String, Any?>()
        private val removals = mutableSetOf<String>()
        private var clearAll = false

        override fun putString(key: String?, value: String?): SharedPreferences.Editor {
            if (key != null) {
                pending[key] = value
                removals.remove(key)
            }
            return this
        }

        override fun putStringSet(key: String?, values: Set<String>?): SharedPreferences.Editor {
            if (key != null) {
                pending[key] = values
                removals.remove(key)
            }
            return this
        }

        override fun putInt(key: String?, value: Int): SharedPreferences.Editor {
            if (key != null) {
                pending[key] = value
                removals.remove(key)
            }
            return this
        }

        override fun putLong(key: String?, value: Long): SharedPreferences.Editor {
            if (key != null) {
                pending[key] = value
                removals.remove(key)
            }
            return this
        }

        override fun putFloat(key: String?, value: Float): SharedPreferences.Editor {
            if (key != null) {
                pending[key] = value
                removals.remove(key)
            }
            return this
        }

        override fun putBoolean(key: String?, value: Boolean): SharedPreferences.Editor {
            if (key != null) {
                pending[key] = value
                removals.remove(key)
            }
            return this
        }

        override fun remove(key: String?): SharedPreferences.Editor {
            if (key != null) {
                removals.add(key)
                pending.remove(key)
            }
            return this
        }

        override fun clear(): SharedPreferences.Editor {
            clearAll = true
            pending.clear()
            removals.clear()
            return this
        }

        private fun applyTo(target: MutableMap<String, Any?>, durableOnly: Boolean = false) {
            if (clearAll) target.clear()
            for (k in removals) {
                if (!durableOnly || k !in failKeys) target.remove(k)
            }
            for ((k, v) in pending) {
                if (!durableOnly || k !in failKeys) target[k] = v
            }
        }

        override fun commit(): Boolean {
            // Perilaku platform: perubahan diterapkan ke memori walau commit
            // gagal. Disk hanya ditulis bila commit berhasil. Kegagalan
            // bisa global (commitShouldFail) atau per kunci (failKeys).
            val fail = commitShouldFail ||
                pending.keys.any { it in failKeys } ||
                removals.any { it in failKeys }
            applyTo(data)
            if (!fail) applyTo(diskData)
            return !fail
        }

        override fun apply() {
            // Deterministik: memori selalu berubah; disk hanya untuk kunci
            // yang tidak dibuat gagal. Kegagalan storage total
            // (commitShouldFail) membuat tulis disk apply() ikut gagal.
            applyTo(data)
            if (!commitShouldFail) applyTo(diskData, durableOnly = true)
        }
    }
}
