# Add project specific ProGuard rules here.
# You can control the set of applied configuration files using the
# proguardFiles setting in build.gradle.
#
# For more details, see
#   http://developer.android.com/guide/developing/tools/proguard.html

# If your project uses WebView with JS, uncomment the following
# and specify the fully qualified class name to the JavaScript interface
# class:
#-keepclassmembers class fqcn.of.javascript.interface.for.webview {
#   public *;
#}

# Uncomment this to preserve the line number information for
# debugging stack traces.
#-keepattributes SourceFile,LineNumberTable

# If you keep the line number information, uncomment this to
# hide the original source file name.
#-renamesourcefileattribute SourceFile

# Capacitor lee por reflexión la anotación @CapacitorPlugin (y sus
# @Permission) de cada plugin para resolver permisos en tiempo de ejecución
# (Plugin.getPermissionStates()). Sin estas reglas, R8 puede despojar esa
# información y la app crashea con NullPointerException apenas se usa un
# plugin con permisos (ej. Geolocation, justo al entrar a Inicio) — nunca se
# ve en el build de debug porque ahí no hay minificación.
-keep class com.getcapacitor.** { *; }
-keep @com.getcapacitor.annotation.CapacitorPlugin class * { *; }
-keep class * extends com.getcapacitor.Plugin { *; }
-keepattributes *Annotation*, Signature, InnerClasses, EnclosingMethod
-dontwarn com.getcapacitor.**
