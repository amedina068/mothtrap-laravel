# Security policy

Only the latest release gets security fixes. If you use an older version, update first.

## Report a security problem

Do not open a public issue, a discussion or a pull request for a security problem. A public report shows the problem to attackers before a fix exists.

1. Open the [private report form](https://github.com/amedina068/mothtrap/security/advisories/new) of the main Mothtrap repo. It is also for the SDKs, the CLI and the protocol.
2. Write `mothtrap-laravel` in the title.
3. Put these items in the report:
   - The version of the package, of Laravel and of PHP.
   - The queue driver and the server (PHP-FPM, Octane or a worker), if they are part of the problem.
   - The steps that show the problem.
   - The effect: what an attacker can read, change or send.
   - A fix, if you have one.

Do not put real events, real stack traces or real keys in the report. Use `example.com` and fake values.

## What happens next

One person maintains this project, so answers are not immediate. The maintainer replies in the advisory, prepares a fix in private and publishes a release. Then the advisory becomes public. It gives you credit, unless you ask to stay anonymous.

## How the package protects data

- The package uses the transport and the scrubber of [mothtrap-php](https://github.com/amedina068/mothtrap-php). The SDK needs `https://` for a public host, and it does not follow a redirect.
- By default, the package sends no request body, no cookies, no `Authorization` header and no arguments of the calls. It sends the id of the user and the IP address of the visitor.
- The message of a `QueryException` has no bindings, and the values in its SQL become `?`.
- The [privacy section](README.md#privacy) of the README has the other rules.
