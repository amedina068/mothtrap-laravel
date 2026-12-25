# Deploys

`php artisan mothtrap:deploy` sends one deploy and prints the result:

```text
Mothtrap accepted the deploy of shop@2.4.0 to production, commit a1b2c3d of acme/shop.
The server answered 202 in 0.05 seconds.
```

The [README](../README.md#send-a-deploy) has the options. The command reads the git files and runs no shell command. With no `.git` folder and no `MOTHTRAP_COMMIT`, the deploy has no commit, and the server still accepts it.

## Laravel Forge

Add the command at the end of the deploy script of the site:

```sh
$FORGE_PHP artisan migrate --force
$FORGE_PHP artisan config:cache
$FORGE_PHP artisan mothtrap:deploy --commit="$FORGE_DEPLOY_COMMIT" --name="forge"
```

## Envoyer

An Envoyer release has no `.git` folder. So set `MOTHTRAP_REPOSITORY=acme/shop` in the environment of the project, and give the commit to the command.

Add a deployment hook after the step "Activate New Release":

```sh
cd {{ release }}
php artisan mothtrap:deploy --commit={{ sha }} --name="envoyer {{ time }}"
```

## GitHub Actions

Add a step after the deploy step. Use the same release as the app:

```yaml
- name: Send the deploy to Mothtrap
  env:
    MOTHTRAP_URL: ${{ secrets.MOTHTRAP_URL }}
    MOTHTRAP_KEY: ${{ secrets.MOTHTRAP_KEY }}
    MOTHTRAP_RELEASE: shop@${{ github.sha }}
    MOTHTRAP_COMMIT: ${{ github.sha }}
    MOTHTRAP_REPOSITORY: ${{ github.repository }}
  run: >-
    php artisan mothtrap:deploy
    --environment=production
    --name="github #${{ github.run_number }}"
    --url="${{ github.server_url }}/${{ github.repository }}/actions/runs/${{ github.run_id }}"
```

## Exit codes

| Case | Exit code | With `--strict` |
|---|---|---|
| The server accepts the deploy. | 0 | 0 |
| The server does not answer, or it refuses the deploy. | 0 | 1 |
| `MOTHTRAP_ENABLED` is `false`, or `MOTHTRAP_URL` or `MOTHTRAP_KEY` is empty. | 0 | 0 |
| `MOTHTRAP_URL` or `MOTHTRAP_KEY` is not valid. | 1 | 1 |
| The key is a browser key (`mtp_` or `rbp_`). | 1 | 1 |
| A value is not valid, for example `--commit=HEAD` or `--repository=https://github.com/acme/shop`. | 1 | 1 |

In the last four cases, the command sends no request. In each case with an error, it prints the cause.

The command waits 2 seconds at most, sends the deploy one time, and ignores an outage pause. To send a deploy again, run the same command.
