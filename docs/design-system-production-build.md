# Deploying the design system assets

Laravel's `@vite` directive requires the `resources/js/design-system.jsx` entry in
`public/build/manifest.json`. A build from before this entry was added causes a
500 when the authenticated page renders.

Build from the same revision as the deployed PHP code:

```sh
npm ci
npm run build
```

The build verifies the manifest and referenced assets. Publish the entire
`public/build` directory from that build alongside the matching application
revision. This directory is ignored by Git, so a Git pull alone does not update
it. Ensure no stale `public/hot` file is present in production. If Laravel's
view cache is stale, run `php artisan view:clear` after deploying.

To verify the deployed files on the server, run the following from the project
root with Node.js available.

```sh
node tools/verify-vite-build.mjs
```

Then open `/design-system` while signed in and confirm the interface loads.

## Server without Node.js

Build locally from the deployed revision. Copy the resulting `public/build`
directory to a private staging directory on the server. From the project root,
run the PHP installer from this repository with the staging path:

```sh
php tools/install-design-system-build.php /path/to/staged-build
```

The installer copies the design system assets, backs up the existing manifest in
`storage/app/design-system-deploy-backups`, and atomically updates the relevant
manifest entries. Existing application entries are preserved. Keep the backup
until the signed-in page has been checked. Remove the staging directory after
verification. If shared entries conflict, deploy the full matching build instead.
