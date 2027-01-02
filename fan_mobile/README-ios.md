# Rally Hub fan app on iPhone

The iPhone app is built from the same code as the Android app (this folder). Every change lands on both.

## Check build (automatic)
GitHub Actions "Fan app iPhone" builds it for the iPhone Simulator on every change. That proves it builds;
it does not put it on a real iPhone.

## Real iPhones (TestFlight, then the App Store)
Apple only lets apps onto iPhones through its own signing. You need:
1. An Apple Developer account (Apple Developer Program, USD 99 a year): https://developer.apple.com/programs/
2. The Expo account that owns the project (rallyhubs-team), as for Android alerts.

Then, on any computer with Node.js (a Mac is not needed):

    cd fan_mobile
    npm ci
    npx eas-cli login
    npx eas-cli build --platform ios --profile production

EAS asks you to sign in to your Apple account once and creates the certificates, the app in
App Store Connect, and the push notification key for alerts. When the build is done:

    npx eas-cli submit --platform ios --latest

The build appears in TestFlight within about 30 minutes: add testers there (up to 100 by email,
no review) or send it for App Store review.

## Apple's payment rule
An iPhone app that sells digital access (the fan packages) must sell it through Apple's In-App
Purchase, not KCB Pay; Apple rejects apps that link to other ways to pay. Before App Store review,
decide: add In-App Purchase for iPhone, or leave buying out of the iPhone app.
