/**
 * Group and membership operations shared by the group and person pages.
 */

/**
 * `options` is merged into the request (e.g. `{ suppressErrorDialog: true }`) so a caller keeps its own error handling.
 */
export function getGroups(options = {}) {
  return window.CRM.APIRequest({ method: "GET", path: "groups/", ...options });
}

export function getGroupMembers(groupId, options = {}) {
  return window.CRM.APIRequest({ method: "GET", path: `groups/${groupId}/members`, ...options });
}

export function getGroupRoles(groupId, options = {}) {
  return window.CRM.APIRequest({ method: "GET", path: `groups/${groupId}/roles`, ...options });
}

/**
 * Create a group from a payload such as `{ groupName, groupType, isSundaySchool }`.
 */
export function createGroup(payload, options = {}) {
  return window.CRM.APIRequest({
    method: "POST",
    path: "groups/",
    data: JSON.stringify(payload),
    ...options,
  });
}

export function addPersonToGroup(groupId, personId, roleId) {
  const params = {
    method: "POST",
    path: `groups/${groupId}/addperson/${personId}`,
  };
  if (roleId) {
    params.data = JSON.stringify({ RoleID: roleId });
  }
  return window.CRM.APIRequest(params);
}

/**
 * After a person is added to a group, tells the user when they are now a Sunday School
 * Teacher who cannot sign in. Informational only; the add has already completed.
 * `done` runs once the notice is dismissed, or at once when there is nothing to say.
 */
export function announceTeacherSignInGap(groupId, personId, done = () => {}) {
  window.CRM.APIRequest({
    method: "GET",
    path: `groups/${groupId}/teacher-sign-in/${personId}`,
    suppressErrorDialog: true,
  })
    .done((result) => {
      const gap = result?.gap;
      if (!gap) {
        done();
        return;
      }
      const title = i18next.t("Teacher cannot sign in yet");
      const base = window.CRM.escapeHtml(
        i18next.t("{{name}} is not a ChurchCRM user yet, so they cannot sign in or use teacher access.", {
          name: gap.name,
        }),
      );
      if (gap.status === "invited") {
        window.CRM.notify(i18next.t("{{name}} has been invited and has not signed in yet.", { name: gap.name }), {
          type: "info",
          delay: 6000,
        });
        done();
      } else if (gap.status === "no-email") {
        const editLink = `<a href="${window.CRM.escapeHtml(result.editUrl)}">${i18next.t("Add an email first")}</a>`;
        window.CRM.alertAction(
          title,
          `${base} ${i18next.t("They have no email address on record, so they cannot be invited.")} ${editLink}`,
          { onClose: done },
        );
      } else if (result.canInvite) {
        window.CRM.confirmAction(
          title,
          `${base} ${i18next.t("Invite them now?")}`,
          () => {
            window.location.href = result.inviteUrl;
          },
          {
            tone: "primary",
            confirmLabel: i18next.t("Invite as user"),
            cancelLabel: i18next.t("Not now"),
            onCancel: done,
          },
        );
      } else {
        window.CRM.alertAction(title, `${base} ${i18next.t("An administrator can send the invite.")}`, {
          onClose: done,
        });
      }
    })
    .fail(() => done());
}

export function removePersonFromGroup(groupId, personId, options = {}) {
  return window.CRM.APIRequest({
    method: "DELETE",
    path: `groups/${groupId}/removeperson/${personId}`,
    ...options,
  });
}

export function addGroup(onCreated) {
  window.CRM.promptAction(
    i18next.t("Add a Group Name"),
    (groupName) => {
      if (!groupName) {
        return;
      }
      createGroup({ groupName }).done((group) => {
        if (onCreated) {
          onCreated(group);
        }
      });
    },
    { value: i18next.t("Default Name Group") },
  );
}

/**
 * Move an existing member to another of the group's roles.
 */
export function setMemberRole(groupId, personId, roleId) {
  return window.CRM.APIRequest({
    method: "POST",
    path: `groups/${groupId}/userRole/${personId}`,
    data: JSON.stringify({ roleID: Number(roleId) }),
  });
}

/**
 * Move several members to one of the group's roles in one request.
 * Resolves to { changed, unchanged, skipped } person ids.
 */
export function setMembersRole(groupId, personIds, roleId) {
  return window.CRM.APIRequest({
    method: "POST",
    path: `groups/${groupId}/members/role`,
    data: JSON.stringify({ personIds: personIds.map(Number), roleID: Number(roleId) }),
  });
}
