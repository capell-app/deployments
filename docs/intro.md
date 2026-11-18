Install a package from the Marketplace and the change turns up in your Git repository. That's the place on GitHub, GitLab or Bitbucket where your developer keeps the site's code.

Your developer first registers an OAuth app with your Git host, and an admin can then give Capell write access to the repository. The installing admin needs access to every site and the Deployment Repository permission. Your own build still installs packages and updates the live site, which Deployments does not do. Connect only one repository, because a second turns automatic publishing off and shows a warning. GitHub is asked for its broad repo permission, and self-hosted Git isn't supported.

Only the Marketplace install and update screens start a change. It writes the package and its version into your repository's package list, the file naming what your site needs. Every new install is written. An update is written only when the package comes with a repository address. When you connect, you pick a direct commit or a pull request. For GitHub and GitLab, auto-merge asks to merge once checks pass. Bitbucket pull requests need manual merging.

The Deployment Repository page lists your last five publishes. Each shows its package, its check status and either the commit's short code or a link to its pull request.
