---
type: fixed
---
Failed build of a Dockerfile with `# check=error=true`, such as the one Rails generates, when a build-time variable has a name like `RAILS_MASTER_KEY`

- Coolify now skips the `SecretsUsedInArgOrEnv` check in such a Dockerfile, and the other checks still fail the build
