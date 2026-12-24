import type { CapacitorConfig } from '@capacitor/cli'

/**
 * The phone app: the same pages as the website, kept inside the app, with the API of the server in .env.app.
 * The id is also in config/salon.php of the server, and can never change once the app is in a store.
 */
const config: CapacitorConfig = {
  appId: 'bd.salonparlour.app',
  appName: 'সেলুন ও পার্লার',
  webDir: 'dist-app',
  backgroundColor: '#FAF7F8',
  // Android prints on the paired printers through our own PaperPlugin; only the iPhone needs Bluetooth LE.
  android: { includePlugins: ['@aparajita/capacitor-biometric-auth', '@aparajita/capacitor-secure-storage', '@capacitor-community/speech-recognition', '@capacitor-community/sqlite', '@capacitor/app', '@capacitor/browser', '@capacitor/filesystem', '@capacitor/push-notifications', '@capacitor/share', '@capacitor/splash-screen'] },
  plugins: {
    // The app hides it when it knows what to show.
    SplashScreen: { launchAutoHide: false, backgroundColor: '#6B1F3D' },
    SystemBars: { insetsHandling: 'native', initialViewportFitValueHint: 'cover', style: 'DARK' },
    PushNotifications: { presentationOptions: ['banner', 'list', 'sound'] },
    CapacitorSQLite: { iosDatabaseLocation: 'Library/CapacitorDatabase', iosExcludeFromBackup: true, iosIsEncryption: true, iosKeychainPrefix: 'salon', androidIsEncryption: true, iosBiometric: { biometricAuth: false }, androidBiometric: { biometricAuth: false } },
  },
}
export default config
