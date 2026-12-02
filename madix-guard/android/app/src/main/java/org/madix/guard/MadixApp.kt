package org.madix.guard

import android.app.Application
import org.madix.guard.data.GuardStore
import org.madix.guard.fcm.FcmSetup
import org.madix.guard.service.GuardService
import org.madix.guard.service.Notifications

class MadixApp : Application() {
    override fun onCreate() {
        super.onCreate()
        Notifications.ensureChannels(this)
        val store = GuardStore.get(this)
        if (store.isPaired) {
            FcmSetup.initialize(this)
            GuardService.start(this)
        }
    }
}
