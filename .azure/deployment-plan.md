# Wilder PTA Tools — assignment-based access rollout

Status: Validated — approved 2026-12-15. Keep Editor for all Azure AD sign-ins.

## 1. Project overview
Modify the existing WordPress plugin for assignment-based permissions and menu visibility.
Wilder only; the historical school-year plan below does not apply to this release.

## 2. Requirements
Production, small existing site, no new infrastructure. Subscription
`97f6936d-7300-4a49-a2ad-cbfee3b28e00`, `PTSAWebsite`, West US 2.
Keep sign-in, existing independent grants, live settings, saved menu choices and admin recovery.
Never turn an account's overlapping positions into copies of all its rights.

## 3. Components and baseline
`Azure Plugin/` (PHP/JS WordPress); PTA Manager, role sync, module and action checks,
WordPress menu customizer. Production reports on 15 Dec: 8 departments, 55 positions,
54 occupied; 71 assignments for 42 accounts. 59 Azure AD users include 19 without
an active assignment. 4 Administrator accounts. Among assigned Azure AD accounts,
6 have Shop Manager and 2 Finance. No hidden links saved for Azure AD or Finance.
The live Azure AD role has both editing and manage_options. No user identities recorded.

## 4. Recipe selection
AZCLI: existing `infra/wp-image/build.sh`, verified clean main and GitHub release,
then image-only update to `wilderptsa-wp`. No App Service, provisioning or environment changes.

## 5. Architecture
Use approved active role IDs, linked department and VP IDs and explicit department
membership. Resolve each task from its remaining sources on each request, independent of
menu hides. Separate configuration and task permissions. Only authorized administrators
can modify access rules; keep AI permissions independent. Preserve specialist roles.
Use current Board of Directors, Calendar Coordinator, VP Community Events and VP
Communications and Technology identities instead of assuming starter roster labels.
Test a before/after comparison with the selected Azure AD baseline, including multiple
positions, no assignments, inherited and revoked rights, admin recovery, and existing workflows.

## 6. Provisioning limit checklist
No new ARM resources or sizing changes. Existing Container App, environment and ACR
reused. Single revision mode, HTTP target 80, one active revision after cutover.
No additional steady-state quota requested.

## 7. Validation proof
Follow-up routing patch 3.148.1, validated 2026-12-15 22:36 UTC:

- Rollback target `wilderptsa-wp:3.148.0`, revision `wilderptsa-wp--0000212`.
  `az containerapp revision list`: Healthy, 100% traffic. `az acr repository show-tags`:
  rollback image present, patch tag unused. Same identity, port and image-only recipe.
- `bash tests/run-all.sh`: 5,890 checks passed, including simulated Graph discovery,
  mailbox-specific preview and publishing, and role editor restrictions.
- `bash tests/integration/run-pta-access.sh`: 230 checks passed including the existing
  policy, original role snapshot, email save and dedicated preview registration.
- `php -l`, IDE diagnostics and `bash infra/wp-image/test-plugin-staging.sh` passed.

All validation checks passed for 3.148.0 (2026-12-15 UTC):

- 22:17 — `node --test tests/test-newsletter-designer-selection.cjs`: 7 passed.
- 22:24 — `bash infra/wp-image/test-plugin-staging.sh`: pinned plugin staging passed.
- 22:26 — `az containerapp show`, `az acr repository show-tags` and
  `az role assignment list` with the target subscription: single revision, port 80,
  existing identity has AcrPull, rollback tag present and new tag unused.
  No infrastructure or RBAC changes; provisioning and ARM what-if do not apply.
- 22:27 — `bash tests/run-all.sh`: 5,867 checks passed. `php -l` and `node --check`
  across 102 changed source and test files: no syntax errors.
- 22:27 — `bash tests/integration/run-pta-access.sh`: 215 checks passed on isolated
  WordPress 7.1.3, PHP 8.3.36 and MariaDB 11.8.9 including legacy role snapshot,
  membership saves, revocation, overlapping duties, hidden routes, and admin access.

Baseline: revision `wilderptsa-wp--0000211`
Healthy at 100%; production image `wilderptsaacr.azurecr.io/wilderptsa-wp:3.147.221`,
confirmed by public asset version. Preserve a reversible role snapshot before activation;
rollback must restore any changed permission state as well as the previous image.
Gate rollout on tests, image/plugin verification, revision health, public smoke checks,
no PHP fatal errors and post-activation permission comparison.

---

# School-year WordPress stack — Azure deployment plan

## Goal

Bicep to **respin** a full Wilder PTSA WordPress environment in `PTSAWebsite` (West US 2) after summer park, without depending on the current live names if they are deleted.

## Non-goals (this pass)

- Do **not** delete or replace the current live App Service / MySQL / Redis yet.
- Summer public site: Free SWA is live; AFD cutover to SWA is in progress (see `infra/school-year-redeploy/scripts/afd-switch-origin.sh`).

## Delivered artifacts

- `infra/school-year-redeploy/main.bicep` + modules (compiles clean)
- `parameters.school-year.bicepparam`
- `scripts/afd-switch-origin.sh` (REST-based; preserves custom domains)
- `README.md`

## Target resources (parameterized)

| Resource | Default SKU / notes |
|----------|---------------------|
| VNet + subnets | app (Web), db (MySQL), aci |
| Private DNS | `privatelink.mysql.database.azure.com` |
| MySQL Flexible Server | B1ms, 64 GB, private, Entra + password bootstrap admin via secure param |
| User-assigned MI | WordPress DB / storage identity |
| App Service Plan | **B1** Linux default (override to P1v3 when slots needed) |
| Web App + optional staging slot | Linux PHP 8.3 (WordPress content deployed separately) |
| Redis | Basic C0 (optional toggle) |
| Storage | backups + media blob container |
| Front Door Standard | endpoint + origin group for App Service + custom domain hooks |
| Log Analytics + App Insights | 30-day retention |
| Free SWA | optional module for summer placeholder (existing resource can be imported/referenced) |

## Deploy command (after approval / when school year)

```bash
az deployment group create -g PTSAWebsite \
  -f infra/school-year-redeploy/main.bicep \
  -p infra/school-year-redeploy/parameters.school-year.bicepparam
```

## Post-deploy (not in Bicep)

1. Restore MySQL from verified dump (`.local-backups` / blob).
2. Deploy wwwroot from `jaburges/wilderwebsite` + PTA Tools plugin from this repo.
3. Point AFD origin group back from SWA → App Service.
4. Smoke: `infra/post-change-smoke.sh`.
