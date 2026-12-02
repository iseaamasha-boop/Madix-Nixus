package org.madix.guard.admin

import android.app.admin.DevicePolicyManager
import android.content.ComponentName
import android.content.Context
import android.content.pm.PackageManager
import android.os.Build
import android.os.UserManager
import org.madix.guard.data.GuardStore

/**
 * Applies and checks the Device Owner protections (PLAN.md layer 1). Each guard is best-effort and
 * only applied when the app is Device Owner; without that role the app still tracks, but cannot
 * block the stronger tampering.
 */
class DpmManager(private val context: Context) {

    private val dpm = context.getSystemService(Context.DEVICE_POLICY_SERVICE) as DevicePolicyManager
    val admin: ComponentName = ComponentName(context, GuardAdminReceiver::class.java)

    val isAdmin: Boolean get() = dpm.isAdminActive(admin)
    val isDeviceOwner: Boolean get() = dpm.isDeviceOwnerApp(context.packageName)

    /** Applies every protection allowed by the current config. Safe to call repeatedly. */
    fun applyAll() {
        if (!isDeviceOwner) return
        val cfg = GuardStore.get(context).config
        runCatching { dpm.setProfileName(admin, "MADIX Guard") }

        // Auto-grant the runtime permissions the service needs, so revocation cannot blind it.
        if (cfg.hardening) grantPermissions()

        setUserRestriction(UserManager.DISALLOW_FACTORY_RESET, cfg.hardening)
        setUserRestriction(UserManager.DISALLOW_SAFE_BOOT, cfg.hardening)
        setUserRestriction(UserManager.DISALLOW_AIRPLANE_MODE, cfg.hardening)
        setUserRestriction(UserManager.DISALLOW_CONFIG_LOCATION, cfg.hardening)
        setUserRestriction(UserManager.DISALLOW_ADD_USER, cfg.hardening)
        setUserRestriction(UserManager.DISALLOW_CONFIG_TETHERING, false)
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
            setUserRestriction(UserManager.DISALLOW_CONFIG_DATE_TIME, cfg.hardening)
        }
        setUserRestriction(UserManager.DISALLOW_DEBUGGING_FEATURES, cfg.blockAdb)
        setUserRestriction(UserManager.DISALLOW_INSTALL_UNKNOWN_SOURCES, false)

        // Keep the app undeletable and unstoppable.
        runCatching { dpm.setUninstallBlocked(admin, context.packageName, true) }

        // Lock-task packages for "lost" mode (our lost screen stays in front).
        runCatching { dpm.setLockTaskPackages(admin, arrayOf(context.packageName)) }

        // Keep the guard before the first unlock / across reboots.
        runCatching {
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) {
                dpm.setGlobalSetting(admin, "stay_on_while_plugged_in", "0")
            }
        }

        // Bind the device to the owner's Google accounts so a factory reset keeps FRP on them.
        applyFrp(cfg.frpAccounts)
    }

    private fun grantPermissions() {
        val perms = listOf(
            android.Manifest.permission.ACCESS_FINE_LOCATION,
            android.Manifest.permission.ACCESS_COARSE_LOCATION,
            android.Manifest.permission.ACCESS_BACKGROUND_LOCATION,
            android.Manifest.permission.CAMERA,
            android.Manifest.permission.READ_PHONE_STATE,
            android.Manifest.permission.READ_PHONE_NUMBERS,
            android.Manifest.permission.RECEIVE_SMS,
            android.Manifest.permission.SEND_SMS,
            android.Manifest.permission.POST_NOTIFICATIONS,
        )
        for (p in perms) {
            runCatching {
                dpm.setPermissionGrantState(admin, context.packageName, p, DevicePolicyManager.PERMISSION_GRANT_STATE_GRANTED)
            }
        }
    }

    private fun applyFrp(accountIds: List<String>) {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.R) return
        runCatching {
            // Factory Reset Protection for Google accounts (ids from the panel).
            dpm.setFactoryResetProtectionPolicy(
                admin,
                android.app.admin.FactoryResetProtectionPolicy.Builder()
                    .setFactoryResetProtectionAccounts(accountIds)
                    .setFactoryResetProtectionEnabled(accountIds.isNotEmpty())
                    .build()
            )
        }
    }

    /** Lock task (kiosk) for the lost screen; keeps the screen in front and the quick panel out. */
    fun startLockTask(activity: android.app.Activity) {
        if (isDeviceOwner) runCatching { activity.startLockTask() }
    }

    fun stopLockTask(activity: android.app.Activity) {
        runCatching { activity.stopLockTask() }
    }

    /** Disables the status bar (quick settings / notifications) while the screen is locked in lost mode. */
    fun setStatusBarDisabled(disabled: Boolean) {
        if (isDeviceOwner) runCatching { dpm.setStatusBarDisabled(admin, disabled) }
    }

    fun setKeyguardDisabled(disabled: Boolean) {
        if (isDeviceOwner) runCatching { dpm.setKeyguardDisabled(admin, disabled) }
    }

    /** Resets the screen-lock password (remote passcode change). Requires device owner. */
    fun resetPasscode(newPin: String): Boolean {
        if (!isDeviceOwner) return false
        return runCatching {
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
                dpm.setResetPasswordToken(admin, ByteArray(32).also { java.security.SecureRandom().nextBytes(it) })
            }
            @Suppress("DEPRECATION")
            dpm.resetPassword(newPin, DevicePolicyManager.RESET_PASSWORD_REQUIRE_ENTRY)
        }.getOrDefault(false)
    }

    fun lockNow() = runCatching { dpm.lockNow() }

    fun wipeData() {
        runCatching {
            val flags = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R)
                DevicePolicyManager.WIPE_EXTERNAL_STORAGE else 0
            dpm.wipeData(flags)
        }
    }

    /** Removes device-owner role so the app can be uninstalled (emergency release / maintenance). */
    fun release() {
        runCatching { dpm.setUninstallBlocked(admin, context.packageName, false) }
        clearRestrictions()
        runCatching { if (isDeviceOwner) dpm.clearDeviceOwnerApp(context.packageName) }
        runCatching { if (isAdmin) dpm.removeActiveAdmin(admin) }
    }

    private fun clearRestrictions() {
        val keys = listOf(
            UserManager.DISALLOW_FACTORY_RESET, UserManager.DISALLOW_SAFE_BOOT, UserManager.DISALLOW_AIRPLANE_MODE,
            UserManager.DISALLOW_CONFIG_LOCATION, UserManager.DISALLOW_ADD_USER, UserManager.DISALLOW_DEBUGGING_FEATURES,
        )
        for (k in keys) runCatching { dpm.clearUserRestriction(admin, k) }
    }

    private fun setUserRestriction(key: String, on: Boolean) {
        runCatching { if (on) dpm.addUserRestriction(admin, key) else dpm.clearUserRestriction(admin, key) }
    }

    /** True when the camera/location/etc. are available for background capture. */
    fun hasPermission(permission: String): Boolean =
        context.checkSelfPermission(permission) == PackageManager.PERMISSION_GRANTED
}
