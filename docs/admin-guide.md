# Using Deployments

This guide is for the people who keep your site's add-on packages up to date: operators who connect the deployment repository and watch what gets published, and owners deciding how releases are applied. No technical knowledge needed. Every step uses the labels you see on screen. The page lives under **System > Deployment Repository**.

## Using Deployments (how-to)

### How to connect your repository to a Git provider

1. Go to **System > Deployment Repository**.
2. If nothing is connected yet you see the message "No deployment repository is connected. Choose a Git provider above to connect the repository used for plugin deployments."
3. Fill in **Repository owner or group**. This is the account or team that owns the repository.
4. Fill in **Repository name**. This is the name of the repository itself.
5. Choose your provider by clicking **Connect GitHub Repository**, **Connect GitLab Repository**, or **Connect Bitbucket Repository**.
6. Complete the sign-in for that provider when it asks you to. Once you approve, you are returned to the page and the repository is connected.

![An operator starts the Git provider sign-in used to connect the repository for package install pull requests.](screenshots/deployment-connection-page.png)

### How to see whether a repository is connected

1. Go to **System > Deployment Repository**.
2. If a repository is connected, the page shows **Connected to {provider} &mdash; {repo}** near the top, along with a **Disconnect** button.
3. If nothing is connected, you instead see the message "No deployment repository is connected. Choose a Git provider above to connect the repository used for plugin deployments." and the three provider buttons.

### How to review recent publishes and read their statuses

1. Go to **System > Deployment Repository**.
2. Look at the **Recent publishes** section. Each row shows the **Package**, the **Reference**, the **Repository checks**, when it was **Published**, and any available **Actions**.
3. The **Reference** links to a pull request when one exists; otherwise it shows the recorded commit or branch reference.
4. Read **Repository checks** for evidence about the recorded commit:
    - **Pending**: checks are running, absent, incomplete, unavailable or unrecognised. Successful check evidence has not been established.
    - **Passed**: the provider returned complete successful repository checks for the recorded commit. This does not verify merge, installation or the live site.
    - **Failed**: repository checks include a non-passing terminal result, including cancellation or skipping. Inspect the provider evidence with your developer.
    - **Cancelled**: the publish was stopped before it finished.
    - **Requirement-change preview**: the proposed package and version constraint were prepared after syntax and repository-policy checks. Composer compatibility, lockfile changes, installation, lifecycle checks, tests and deployment remain unverified.
5. If nothing has run yet you see "No Composer requirement publishes have been recorded for this repository yet."

### How to cancel a publication pull request

1. Go to **System > Deployment Repository** and find the row in **Recent publishes**.
2. An eligible pull-request publication shows a **Cancel** button in its **Actions**. Requirement-change previews, completed publications, and rows without a pull request cannot be cancelled here.
3. Click **Cancel**.
4. Confirm when asked "Cancel this pending deployment publication pull request?"
5. The publish stops and its status moves to **Cancelled**.

### How to choose the Install policy

1. Go to **System > Deployment Repository** before connecting a repository.
2. Choose the **Install policy** that matches how you want package changes applied.
3. The selected policy is included when you use one of the provider connection actions; it is not saved separately on the page.

### How to disconnect the repository

1. Go to **System > Deployment Repository**.
2. Click **Disconnect** next to **Connected to {provider} &mdash; {repo}**.
3. Confirm when asked "Are you sure you want to disconnect this deployment repository?"
4. The repository is disconnected. To start again, connect a provider as above.

## Rolling out Deployments (for owners)

### Connect first

- Connect the deployment repository. Nothing happens here until a repository is connected. Enter the **Repository owner or group** and **Repository name**, choose the **Install policy**, pick a provider with **Connect GitHub Repository**, **Connect GitLab Repository**, or **Connect Bitbucket Repository**, and complete the sign-in. This is the repository where Composer requirement changes are published.

### Choose how changes are applied

- Install policy. Decide how package changes are handled once they are published. Pick the option that fits how cautious you want to be, then save. When in doubt, prefer the safer choice and review publishes in **Recent publishes** before relying on them.

### Watch, then decide

- Use **Recent publishes** as your status view. **Passed** means complete successful repository checks were observed for the recorded commit; verify merge, installation and the live site separately. **Pending** also covers absent, unavailable, incomplete or unrecognised check evidence; inspect the repository before progressing. **Failed** is the one to act on: tell your developer. A **Requirement-change preview** shows the proposed change and lists the checks still required. Follow the [host verification workflow](overview.admin.md#host-verification-workflow) before treating the requirement as compatible.

### Disconnecting

- Use **Disconnect** to stop using a repository. You can reconnect later. Disconnecting does not undo changes that have already been published.

## Troubleshooting

| What you see                                                                                                                | What it means                                  | What to do                                                                                                                                                                                             |
| --------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| "No deployment repository is connected. Choose a Git provider above to connect the repository used for plugin deployments." | No repository is connected yet                 | Enter the **Repository owner or group** and **Repository name**, then click **Connect GitHub Repository**, **Connect GitLab Repository**, or **Connect Bitbucket Repository** and complete the sign-in |
| A publish shows **Failed**                                                                                                  | Repository checks did not pass                 | Tell your developer and share the **Repository checks** and recorded **Reference**                                                                                                                     |
| A publish stays on **Pending**                                                                                              | Checks are pending or evidence is incomplete   | Inspect the provider reference before progressing; cancel it only when its eligible pull-request row shows **Cancel**                                                                                  |
| "No Composer requirement publishes have been recorded for this repository yet."                                             | Nothing has been published for this repository | This is normal for a new connection; it fills in once changes are published                                                                                                                            |
| You expected a change but see a **Requirement-change preview**                                                              | Only a requirement-change preview was prepared | Ask your developer to run Composer resolution, review the lockfile and complete host lifecycle, test and deployment checks                                                                             |
| The **Disconnect** button is missing                                                                                        | No repository is connected                     | Connect a provider first; **Disconnect** only appears once **Connected to {provider} &mdash; {repo}** is shown                                                                                         |

Previously stored Passed results remain Pending until their evidence is revalidated. Missing totals, malformed responses, incomplete pagination or unavailable provider evidence cannot establish Passed. Checks from GitHub include both check runs and commit-status contexts. Evidence collection reads up to 20 pages per list; larger responses stay Pending rather than claiming a complete check.
