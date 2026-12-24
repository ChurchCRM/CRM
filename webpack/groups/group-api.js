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
