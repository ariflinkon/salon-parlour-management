/// <reference types="vite/client" />
interface ImportMetaEnv { readonly VITE_BASE?: string }

/** Whether these pages are inside the phone app. Fixed while building, so the website carries nothing of the app. */
declare const __APP__: boolean
/** Whether the Android app was built with its file from Firebase. */
declare const __FCM__: boolean
