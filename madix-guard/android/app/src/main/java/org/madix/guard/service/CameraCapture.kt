package org.madix.guard.service

import android.content.Context
import android.content.pm.PackageManager
import android.graphics.ImageFormat
import android.hardware.camera2.CameraCharacteristics
import android.hardware.camera2.CameraDevice
import android.hardware.camera2.CameraManager
import android.hardware.camera2.CameraMetadata
import android.hardware.camera2.CaptureRequest
import android.media.ImageReader
import android.os.Handler
import android.os.HandlerThread
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit

/**
 * Silent single still from the front or back camera (intruder photo, photo command). No preview,
 * no shutter sound. Returns JPEG bytes or null when no camera or permission.
 */
class CameraCapture(private val context: Context) {

    fun capture(facing: String): ByteArray? {
        if (context.checkSelfPermission(android.Manifest.permission.CAMERA) != PackageManager.PERMISSION_GRANTED) return null
        val manager = context.getSystemService(Context.CAMERA_SERVICE) as CameraManager
        val cameraId = pickCamera(manager, facing) ?: return null
        val thread = HandlerThread("guard-cam").apply { start() }
        val handler = Handler(thread.looper)
        var jpeg: ByteArray? = null
        val done = CountDownLatch(1)
        val reader = ImageReader.newInstance(1280, 960, ImageFormat.JPEG, 1)
        reader.setOnImageAvailableListener({ r ->
            runCatching {
                val image = r.acquireLatestImage()
                val buffer = image.planes[0].buffer
                jpeg = ByteArray(buffer.remaining()).also { buffer.get(it) }
                image.close()
            }
            done.countDown()
        }, handler)

        runCatching {
            @Suppress("MissingPermission")
            manager.openCamera(cameraId, object : CameraDevice.StateCallback() {
                override fun onOpened(camera: CameraDevice) {
                    runCatching {
                        val request = camera.createCaptureRequest(CameraDevice.TEMPLATE_STILL_CAPTURE).apply {
                            addTarget(reader.surface)
                            set(CaptureRequest.CONTROL_AF_MODE, CaptureRequest.CONTROL_AF_MODE_CONTINUOUS_PICTURE)
                            set(CaptureRequest.JPEG_ORIENTATION, 0)
                        }
                        camera.createCaptureSession(listOf(reader.surface), object : android.hardware.camera2.CameraCaptureSession.StateCallback() {
                            override fun onConfigured(session: android.hardware.camera2.CameraCaptureSession) {
                                // brief delay for exposure to settle
                                handler.postDelayed({
                                    runCatching { session.capture(request.build(), null, handler) }
                                }, 350)
                            }
                            override fun onConfigureFailed(session: android.hardware.camera2.CameraCaptureSession) { done.countDown() }
                        }, handler)
                    }.onFailure { done.countDown() }
                }
                override fun onDisconnected(camera: CameraDevice) { camera.close(); done.countDown() }
                override fun onError(camera: CameraDevice, error: Int) { camera.close(); done.countDown() }
            }, handler)
        }.onFailure { done.countDown() }

        done.await(8, TimeUnit.SECONDS)
        runCatching { reader.close() }
        thread.quitSafely()
        return jpeg
    }

    private fun pickCamera(manager: CameraManager, facing: String): String? {
        val want = if (facing == "back") CameraMetadata.LENS_FACING_BACK else CameraMetadata.LENS_FACING_FRONT
        var fallback: String? = null
        for (id in manager.cameraIdList) {
            val lens = manager.getCameraCharacteristics(id).get(CameraCharacteristics.LENS_FACING)
            if (lens == want) return id
            if (fallback == null) fallback = id
        }
        return fallback
    }
}
