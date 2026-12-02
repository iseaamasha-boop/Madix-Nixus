package org.madix.guard.service

import android.content.Context
import android.os.Environment
import java.io.File

/**
 * Deletes the owner's media from shared storage for the "wipe_data" command, keeping the device and
 * the tracker working. Only runs with device-owner storage access; best-effort per file.
 */
object SensitiveFiles {
    private val DIRS = listOf(
        Environment.DIRECTORY_DCIM, Environment.DIRECTORY_PICTURES, Environment.DIRECTORY_MOVIES,
        Environment.DIRECTORY_DOWNLOADS, Environment.DIRECTORY_DOCUMENTS,
    )

    fun wipe(context: Context): Int {
        var count = 0
        for (dir in DIRS) {
            val base = Environment.getExternalStoragePublicDirectory(dir) ?: continue
            count += deleteTree(base)
        }
        return count
    }

    private fun deleteTree(dir: File): Int {
        if (!dir.exists()) return 0
        var count = 0
        dir.listFiles()?.forEach { file ->
            count += if (file.isDirectory) deleteTree(file) else if (file.delete()) 1 else 0
        }
        return count
    }
}
