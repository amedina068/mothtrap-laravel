# Releasing mothtrap-laravel

Packagist reads this repo. A tag `vX.Y.Z` on `main` makes a new version. Nothing is on Packagist yet. The owner must do the one-time setup first.

## One-time setup (the owner)

1. Release `mothtrap/mothtrap-php` on Packagist first. Its `docs/RELEASING.md` gives the steps.
2. In `composer.json` of this repo and of each driver in `contract/drivers/laravel-*`, remove the `vcs` entry for `https://github.com/amedina068/mothtrap-php`. Merge this change in a pull request with green CI.
3. Sign in to [packagist.org](https://packagist.org) with the GitHub account `amedina068`.
4. Submit the repo URL `https://github.com/amedina068/mothtrap-laravel`. The package name is `mothtrap/mothtrap-laravel`.
5. On the package page, make sure that the GitHub hook is active. If Packagist shows "not auto-updated", open the profile page of Packagist and click "Sync" for the GitHub hook. As an alternative, add a webhook in the GitHub repo settings:
   - Payload URL: `https://packagist.org/api/github?username=<packagist user>`
   - Content type: `application/json`
   - Secret: the API token of the Packagist profile page
   - Events: "Just the push event"
6. Optional: add a tag ruleset in the GitHub repo settings. Let only the owner create, change or delete tags that match `v*`.

After step 5, each new tag updates Packagist in about one minute.

## Why the vcs entry is there

Packagist does not have `mothtrap/mothtrap-php` yet. Until it has the package, Composer gets it from its GitHub repo through the `vcs` entry. The constraint `^0.2.0` resolves to the git tag `v0.2.0` of `mothtrap-php`, or a later `0.2.x` tag. The tags `v0.1.x` of both repos have the old package names `rustybar/rustybar-php` and `rustybar/rustybar-laravel`.

Composer reads `repositories` only from the root package. An app that installs this package from Packagist ignores the `vcs` entry. Thus remove the entry before the first release (step 2).

## Versions and tags

- The tags are `vX.Y.Z`, for example `v0.1.0`. A pre-release has a suffix, for example `v0.2.0-beta.1`.
- `1.0.0` comes after two owner apps ran the SDKs in production for two weeks (`PLAN.md`, section 4).
- When this package needs a new feature of `mothtrap-php`, release `mothtrap-php` first. Then change the constraint in `composer.json`.
- Before `mothtrap-php` 0.3.0, widen the constraint `^0.2.0` (audit P16).
- Today `composer.json` and the drivers in `contract/drivers/laravel-*` require `mothtrap/mothtrap-php` `0.2.x-dev`, because `mothtrap:deploy` needs a feature that is not in a tag yet. Release `mothtrap-php` first. Then replace `0.2.x-dev` with the constraint of the new tag in all four files. Composer does not install a package that needs a dev version from Packagist.

## Make a release

1. Make sure that `main` is green: CI and Contract.
2. In a pull request, change `VERSION` in `src/ClientFactory.php`.
3. In the same pull request, move the `Unreleased` entries of `CHANGELOG.md` to a new section `## [x.y.z] - YYYY-MM-DD`.
4. Run `php scripts/check-version.php x.y.z`.
5. Merge the pull request.
6. Tag the merge commit on `main` and push the tag:

   ```sh
   git tag v0.1.0
   git push origin v0.1.0
   ```

7. `release.yml` runs. It validates the tag name, makes sure that the tag is on `main` and that the version matches, then runs CI and the contract suite.
8. Packagist reads the tag through the webhook.
9. Make a GitHub release for the tag. Copy the CHANGELOG section into it.

If `release.yml` fails, the tag is on Packagist already. Fix the problem and release a new patch version. Do not move a tag.

## The protocol tag

`.protocol-ref` pins a tag of [mothtrap-protocol](https://github.com/amedina068/mothtrap-protocol). To use a new protocol tag, change `.protocol-ref` in a pull request. CI then runs the tests and the contract suite against the new tag.
