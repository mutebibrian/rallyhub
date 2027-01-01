/**
 * Adds Firebase (needed for phone alerts on Android) when google-services.json is present.
 * The build on GitHub writes that file from the GOOGLE_SERVICES_JSON secret; it is not kept in the repository.
 * Without it the app still builds, and the Alerts screen says alerts are coming soon.
 */
const fs = require('fs');
const path = require('path');

module.exports = ({ config }) => {
  const hasFirebase = fs.existsSync(path.join(process.cwd(), 'google-services.json'));
  return {
    ...config,
    android: { ...config.android, ...(hasFirebase ? { googleServicesFile: './google-services.json' } : {}) },
    extra: { ...config.extra, pushReady: { android: hasFirebase, ios: true } },
  };
};
