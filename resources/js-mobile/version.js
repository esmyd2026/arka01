// Versión de la app, en un solo lugar.
//
// Nace de un problema real de esta sesión: el APK instalado en el teléfono
// era de siete semanas antes y no había forma de darse cuenta desde la app —
// se estuvo depurando un login que en el código ya estaba arreglado, pero que
// ese APK no tenía. La pantalla de entrada la muestra en chico al pie, así
// que alcanza con mirar el teléfono para saber qué build está corriendo.
//
// Tiene que quedar igual que `versionName` en android/app/build.gradle.
export const APP_VERSION = '1.1.0';
