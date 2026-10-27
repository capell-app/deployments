# Deployments

<!-- prettier-ignore-start -->

## What it does

Deployments connects Capell to the Git repository used for package changes. An authorised package workflow can add a Composer requirement by direct commit or pull request, and Capell then shows the provider's check status. The package does not run or roll back the server deployment itself; a failed provider check still needs attention in the repository or deployment platform.

## Setup requirements

Run the package migrations and configure an OAuth client ID and secret for at least one supported provider: GitHub, GitLab, or Bitbucket. The provider application must allow the Capell callback route and have enough repository access to read `composer.json`, create commits and branches, open or close pull requests, and read check status. **System health** reports when no provider OAuth client is configured.

The page is available only while `capell-deployments.enabled` is enabled. There is no in-admin OAuth settings form; a developer or host operator supplies the credentials through the `capell-deployments` configuration.

## Where it appears and who can use it

Open **System > Deployment Repository**. A connection summary can also appear on the **System health** dashboard.

- `View:DeploymentConnectionPage` can see active repository coordinates, install policy, and recent publication details.
- `Manage:DeploymentConnectionPage` can connect or disconnect repositories and cancel eligible pull-request publications. Composer publication requests also fail closed unless the initiating account has this permission.

## Connect a repository

Enter the repository owner or group and repository name, choose an install policy, then select the configured Git provider. The connection is completed on the provider's OAuth screen.

- **Direct commit** writes the Composer change to the repository's default branch. Use this only when branch protection and your release process make direct changes acceptable.
- **Pull request, auto-merge on green CI** creates a package branch and pull request and requests auto-merge when the provider reports successful checks.
- **Pull request, manual review** leaves the pull request for a person to review and merge.

The standard publishing integration refuses to guess when more than one active repository connection exists. Keep one active connection unless the calling integration explicitly selects a repository. Disconnecting a connection also removes its stored recent-publication history; it does not undo commits, close unrelated pull requests, or reverse a deployment that already ran.

## Publication lifecycle and recovery

Package publication starts from another authorised workflow; **Deployment Repository** has no general-purpose deploy button. The page shows the five most recent Composer publications per connection, including package and constraint, status, branch, commit or pull-request reference, and time. Non-final provider status is refreshed when the page is viewed, no more than once every five minutes. A **Requirement-change preview** (the stored `dry_run` status) reads `composer.json`, validates the package name and version constraint syntax and any supplied repository URL against host policy, and prepares the proposed JSON change without writing it to the provider. The result includes the proposed `RepoFile`; the history shows the package and constraint alongside the performed and remaining checks. It does not run Composer dependency resolution, update the lockfile, install packages, exercise package lifecycle, run tests or deploy. A syntactically valid requirement can still conflict with the host. Complete these steps in the host's [verification workflow](#host-verification-workflow) before relying on compatibility.

### Host verification workflow

Review the proposed requirement against the host repository, run Composer dependency resolution there and review the resulting lockfile, then run the host's installation/lifecycle checks and tests before deployment. Use that repository's documented CI and deployment checks; this package does not supply or attest those checks. Host publish hooks can add checks, but the default preview does not claim them.

You can cancel a non-final pull-request publication while it still has a provider pull request. Cancellation closes that pull request and marks the Capell record cancelled; it cannot cancel a direct commit or a successful publication, and it is not a rollback.

If a publication is **Failed**, open its provider reference and inspect the repository checks or deployment pipeline. Fix provider credentials, branch protection, Composer resolution, or the external CI failure there, then retry from the workflow that requested the package change. If OAuth reports an invalid session or token exchange failure, start the connection again; expired GitLab and Bitbucket tokens are refreshed automatically when a usable refresh token is available, but a failed refresh keeps the existing connection rather than silently replacing it.

## Security and visible data

Access and refresh tokens are stored encrypted. Capell also stores the provider, repository coordinates, default branch, install policy, package name and constraint, branch, commit SHA, pull-request reference, status, and timestamps. Treat view access as repository metadata access. Any extra Composer repository URL supplied by an integration must use HTTPS on an approved host; credential-bearing and unapproved URLs are rejected.

---

For how to use Deployments, see the [admin guide](admin-guide.md).
For developers: see the [README](../README.md).

<!-- prettier-ignore-end -->
