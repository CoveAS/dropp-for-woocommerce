# Deploy

The plugin goes live on WordPress.org through its SVN repository, `https://plugins.svn.wordpress.org/dropp-for-woocommerce`. A push to GitHub does not go live.

## Steps

1. Merge all changes into `main` and push.
2. Make a release commit, `Release #.#.#`. In `readme.txt`, set `Stable tag` to the new version and add the changelog entry. Update `Tested up to` and `WC tested up to` when they change.
3. Tag the release commit with the bare version, for example `git tag 2.1.20`. Push the tag.
4. Use Node 22. `npm run production` fails on Node 26 with a `yargs` error.
5. Run the deploy from outside the plugin folder: `php path/to/dropp-for-woocommerce/deploy.php $svn_username`.
6. Read the list of SVN changes. Type `y` to commit.

## What deploy.php does

- It reads the version from the git tag on the current commit. It stops when the tag is not `#.#.#`, when the tag already exists in SVN, or when `Stable tag` in `readme.txt` does not match.
- It runs `npm ci && npm run production`. The built files in `assets/` are not in git.
- It copies the plugin into `trunk/` of an SVN checkout. The checkout folder comes from the `svn_dir` file in the plugin folder. Without that file it uses `/tmp/dropp-svn`.
- It replaces `###DROPP_VERSION###`, `###WP_VERSION###` and `###WC_VERSION###` with the real values.
- It removes development files, such as `deploy/`, `node_modules/`, `CLAUDE.md` and this file.
- It commits `trunk/` to SVN, then copies it to `tags/#.#.#` and commits again.
