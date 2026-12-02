package org.madix.guard.service

import android.content.Context
import android.media.AudioAttributes
import android.media.AudioManager
import android.media.MediaPlayer
import android.media.RingtoneManager
import android.os.Handler
import android.os.Looper
import android.os.VibrationEffect
import android.os.Vibrator

/** Loud siren at full volume, overriding silent mode, with vibration. Used by the alarm command. */
class AlarmPlayer(private val context: Context) {

    private var player: MediaPlayer? = null
    private var previousVolume = -1
    private val handler = Handler(Looper.getMainLooper())

    fun play(seconds: Int) {
        stop()
        val audio = context.getSystemService(Context.AUDIO_SERVICE) as AudioManager
        previousVolume = audio.getStreamVolume(AudioManager.STREAM_ALARM)
        runCatching { audio.setStreamVolume(AudioManager.STREAM_ALARM, audio.getStreamMaxVolume(AudioManager.STREAM_ALARM), 0) }
        val uri = RingtoneManager.getActualDefaultRingtoneUri(context, RingtoneManager.TYPE_ALARM)
            ?: RingtoneManager.getDefaultUri(RingtoneManager.TYPE_RINGTONE)
        player = MediaPlayer().apply {
            runCatching {
                setDataSource(context, uri)
                setAudioAttributes(
                    AudioAttributes.Builder()
                        .setUsage(AudioAttributes.USAGE_ALARM)
                        .setContentType(AudioAttributes.CONTENT_TYPE_SONIFICATION)
                        .build()
                )
                isLooping = true
                prepare()
                start()
            }
        }
        vibrate(seconds)
        handler.postDelayed({ stop() }, seconds * 1000L)
    }

    private fun vibrate(seconds: Int) {
        val vibrator = context.getSystemService(Context.VIBRATOR_SERVICE) as? Vibrator ?: return
        val pattern = longArrayOf(0, 600, 300)
        runCatching { vibrator.vibrate(VibrationEffect.createWaveform(pattern, 0)) }
        handler.postDelayed({ runCatching { vibrator.cancel() } }, seconds * 1000L)
    }

    fun stop() {
        handler.removeCallbacksAndMessages(null)
        player?.runCatching { stop(); release() }
        player = null
        if (previousVolume >= 0) {
            val audio = context.getSystemService(Context.AUDIO_SERVICE) as AudioManager
            runCatching { audio.setStreamVolume(AudioManager.STREAM_ALARM, previousVolume, 0) }
            previousVolume = -1
        }
        runCatching { (context.getSystemService(Context.VIBRATOR_SERVICE) as? Vibrator)?.cancel() }
    }
}
