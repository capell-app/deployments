# Changelog

All notable changes to `capell-app/deployments` will be documented in this file.

## Unreleased

- Capell opens a pull request by default, and a person merges it. Capell never merges by itself. Connections that were set to merge once the checks pass now wait for you; review their open pull requests. A direct commit is still there to choose.
- The connection page and each new pull request say that only `composer.json` changes, and that a repository which keeps `composer.lock` needs it updated in the pull request before the merge.
- A repository is connected only when GitHub, GitLab or Bitbucket confirms its name, so a typing mistake is reported at once.
- After signing in at the Git host you return to **Deployment Repository**, with a message that says whether the repository is connected.
- Publishing a package again while its GitHub pull request is open updates that pull request.
- **Cancel** says so when the Git host does not close the pull request, and the publication stays as it is.
- The connection page says in words why a connect button cannot be used yet, and what happens to a change in a repository without automatic checks.
- The page that connects a repository is closed while the extension is off.
- While the extension is off it publishes nothing. Before, the Marketplace could still publish to a repository that was connected earlier, the sync still ran every five minutes, and the sign-in callbacks still answered. On a site that saves its routes with `route:cache` the callbacks follow the extension's state at each request, so turning it on needs no new deployment.
- Coming back from GitHub, GitLab or Bitbucket after your admin session has ended now takes you to sign in. It used to be an error page on a site without a route named `login`.
- Requirement additions and removals now edit `composer.json` as text, so only the requirement line changes. Empty objects such as `require-dev`, non-ASCII text and the file's own indentation are no longer rewritten.
- Uninstalling a Marketplace extension with Delete package removes its requirement from the deployment repository. Deployments registers a `MarketplaceComposerRemovalAuthorizer` that records the signed-in global actor's approval at queue time and publishes on the queue worker with a use-once, attempt-bound approval, a repository lock and a compare-and-swap commit. It requires `capell-app/marketplace ^1.0.79`.
- The manifest declares the five-minute `capell:deployments:sync-marketplace-publications` scheduled job.

### Upgrade note: `GitProviderContract` changed

Custom Git providers must be updated before upgrading, because PHP refuses to load an implementation whose signatures no longer match:

- `getFile()` takes an optional `?string $ref = null` (a branch name or commit SHA; the default branch when null).
- `commitFiles()` takes an optional `?string $expectedHeadSha = null`. When given, the provider must refuse the commit with `DeploymentBranchMovedException` if the branch has moved past that SHA.
- `findOpenPullRequestForBranch()` must return an open pull request from the head branch whatever its base branch.
- `RepoFile` has an optional `lastCommitId`, which GitLab uses to refuse a stale update.

### Publishing

- Publishes to one repository run one at a time under a cache lock (`publish_lock_store`, `publish_lock_wait_seconds`), and every commit is made against the head it was read at, so concurrent installs never overwrite each other's requirement.
- Pull request branches are named from the full Composer name plus a short hash. An open pull request into the default branch for the package receives the exact requested constraint, including one opened under the old `capell/add-extension-<name>` branch before this release. Branches are never reset or deleted: a branch with no open pull request into the default branch is left alone and the next free name (`-2` to `-10`) is used. A requirement already on the default branch is recorded without a pull request.
- A branch protection refusal is reported with what to allow on the repository.
- A publish that fails after creating its branch leaves that branch in the repository; its retry uses the next free name. Delete left-over `capell/add-extension-*` branches that have no open pull request.
- An after-publish hook or listener failure no longer lets the same operation publish twice.

- Added `DeploymentPublishHookRegistry` before/after/failure hooks for deployment maintenance coordination around Composer requirement publishes.
- Emits `DeploymentPublishSucceeded` and `DeploymentPublishFailed` around Composer requirement publishes so install workflows, Diagnostics, and other Operations packages can react to deployment lifecycle outcomes.

### 2026-06-04

- Registered `DeploymentConnectionFilamentWidget` on the System Health dashboard and gated it with the same deployment page view/manage permissions so repository coordinates are not shown to unauthorised dashboard users.
- Replaced the OAuth `repo_name = app` placeholder flow with repository owner/name entry before OAuth; callbacks now consume those coordinates from one-time OAuth state.
- Disabled connect buttons until repository coordinates are present and the selected provider has an OAuth client id configured.
- Made the bound `PublishesComposerChanges` publisher fail loudly when multiple active deployment connections exist, and documented the explicit-connection action path for consuming install flows.

### 2026-06-03

- Replaced the stub `DeploymentsHealthCheck` with real diagnostics: it now verifies the `deployment_connections` storage table exists and that at least one Git provider has an OAuth client id configured, reporting only provider names (never credential values).
- Rewrote the marketplace summary, manifest description, and Composer description to describe the buyer outcome (no-terminal extension installs via reviewed pull requests) instead of internal plumbing.
- Promoted the two real connection-page screenshots (light and dark) into `marketplace.screenshots`.
- Dropped the unbacked `console` surface and `deployments-console` capability from the manifest, as no console command ships in this package.

- Prepared package metadata and documentation for ongoing Capell 0.0.x package work.
