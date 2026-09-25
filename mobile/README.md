# Talimi Mobile

Capacitor native wrapper for the production Talimi app.

## What It Loads

- App URL: `https://beta.talimi.co`
- API URL used by the web app: `https://api.talimi.co`
- iOS bundle ID / Android package: `co.talimi.mobile`

## Login Persistence

The production web app already stores the Sanctum auth token in browser storage after login. In Capacitor, the app runs inside a persistent native WebView, so the same login survives app restarts on iOS and Android. This saves the session and user details, not the raw password.

## Commands

```sh
npm install
npm run doctor
npm run sync
npm run open:ios
npm run open:android
```

Use Xcode or Android Studio from there to choose signing profiles, devices, and release builds.

## Local Build Checks

```sh
npm run build:ios:sim
npm run build:android:debug
```

Android requires JDK 21 for this Capacitor version. If the Android build says `invalid source release: 21`, install/select JDK 21 in Android Studio or set `JAVA_HOME` to a JDK 21 path.
