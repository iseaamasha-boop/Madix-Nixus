# Keep framework entry points referenced only from the manifest.
-keep class org.madix.guard.MadixApp
-keep class org.madix.guard.admin.GuardAdminReceiver { *; }
-keep class org.madix.guard.service.** { *; }
-keep class org.madix.guard.sms.SmsReceiver
-keep class org.madix.guard.fcm.GuardFcmService
-keep class org.madix.guard.ui.** { *; }

# Firebase messaging.
-keep class com.google.firebase.** { *; }
-dontwarn com.google.firebase.**

# org.json is provided by the platform.
-dontwarn org.json.**
