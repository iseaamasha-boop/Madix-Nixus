package org.madix.guard.core

import org.json.JSONArray
import org.json.JSONObject

/** Thin, null-safe wrappers over org.json so the rest of the app never touches checked exceptions. */
object Json {

    class Obj(val raw: JSONObject = JSONObject()) {
        fun has(key: String): Boolean = raw.has(key) && !raw.isNull(key)
        fun stringOrNull(key: String): String? = if (has(key)) raw.optString(key, null) else null
        fun string(key: String, def: String = ""): String = raw.optString(key, def)
        fun intOr(key: String, def: Int): Int = raw.optInt(key, def)
        fun longOr(key: String, def: Long): Long = raw.optLong(key, def)
        fun doubleOrNull(key: String): Double? = if (has(key)) raw.optDouble(key) else null
        fun boolOr(key: String, def: Boolean): Boolean = raw.optBoolean(key, def)
        fun obj(key: String): Obj? = raw.optJSONObject(key)?.let { Obj(it) }
        fun arr(key: String): Arr? = raw.optJSONArray(key)?.let { Arr(it) }

        fun put(key: String, value: Any?): Obj {
            raw.put(key, value ?: JSONObject.NULL)
            return this
        }

        fun putOpt(key: String, value: Any?): Obj {
            if (value != null) raw.put(key, value)
            return this
        }

        override fun toString(): String = raw.toString()
    }

    class Arr(val raw: JSONArray = JSONArray()) : Iterable<Obj> {
        val size: Int get() = raw.length()
        fun objAt(i: Int): Obj? = raw.optJSONObject(i)?.let { Obj(it) }
        fun stringAt(i: Int): String? = if (raw.isNull(i)) null else raw.optString(i)
        fun add(value: Any?): Arr { raw.put(value ?: JSONObject.NULL); return this }
        override fun iterator(): Iterator<Obj> = (0 until size).mapNotNull { objAt(it) }.iterator()
        fun strings(): List<String> = (0 until size).mapNotNull { stringAt(it) }
        override fun toString(): String = raw.toString()
    }

    fun parse(text: String?): Obj? {
        if (text.isNullOrBlank()) return null
        return try {
            Obj(JSONObject(text))
        } catch (_: Exception) {
            null
        }
    }

    fun obj(): Obj = Obj()
    fun arr(): Arr = Arr()
}
