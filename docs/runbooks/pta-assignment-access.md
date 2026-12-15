# PTA Tools access and handover (3.148.0)

## Giving someone a duty

1. In **PTA Tools → PTA Roles**, assign the site account to the position. If there is no named position, choose the department in **Access & AI → Automatic access from PTA Roles** and add a direct member instead. Avoid doing both unless access should continue after the person leaves the position.
2. In **Access & AI**, review the tasks for the position, home department and any department it leads. Department changes affect everyone in that department. Sensitive tasks, such as dispatch, are position-only. Check **Preview permissions** for the account. Disabled modules are not turned on by assigning tasks.
3. For tasks marked *assigned*, choose the specific event, sheet, class or form under the same task and save. Existing local event authors, sheet creators, class authors/chaperones and named form reviewers still need the relevant task. An Outlook sync account is not treated as the event organizer. Ticket scanning and seat assignment use the linked event.
4. On handover, end the old assignment and remove any separate direct membership that should end. Changes apply on the next request. Review independent WordPress grants and per-record assignments separately; they do not transfer to the next occupant. Previously scheduled mail is not cancelled.

**Hide link** changes navigation only, not access. Another eligible role or duty can keep a link visible. Remove the task to revoke access. Use **Access & AI → WordPress menu visibility** for the independent WordPress roles. Site administrators retain recovery access. Account connections, delivery settings, calendar defaults and synchronization are in **Settings**; backups, schedules and logs are in **Maintenance**.

## Upgrade and rollback

- Keep an independent WordPress administrator available. Verify **Access & AI** shows the expected roster and preview an officer, a department member and an unassigned Microsoft account. The last should still be able to edit pages, but should have no assignment-based PTA access. Verify Finance and Shop Manager separately.
- The initial policy (`pta_assignment_policy_v1`) matches known names once, then uses IDs and creation dates. New positions inherit their department but need explicit position tasks. Updated Microsoft titles do not grant positions. The upgrade does not rewrite individual account roles or AI connector scopes.
- For a code rollback use the previous known-good image per the [image runbook](../../infra/wp-image/README.md). **Changing the image does not undo database changes.** Check the actual `azuread` role and plugin database version after the old code starts. Older code may reapply blanket grants. Do not restore the full WordPress roles option or touch unrelated roles.
- Restoring the previous `azuread` capabilities from `pta_azuread_before_assignment_access` would restore site settings access to every Microsoft user. Only do this with explicit approval after comparing the snapshot with the current role, using WordPress role APIs. Preserve the policy for a retry. Verify the version upgrade runs when rolling forward again, and recheck the role, policy, administrator and unassigned account.
