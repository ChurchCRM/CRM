/**
 * Group and membership operations shared by the group and person pages.
 */

export function getGroups() {
  return window.CRM.APIRequest({ method: "GET", path: "groups/" });
}

export function getGroupRoles(groupId) {
  return window.CRM.APIRequest({ method: "GET", path: `groups/${groupId}/roles` });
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

export function removePersonFromGroup(groupId, personId) {
  return window.CRM.APIRequest({
    method: "DELETE",
    path: `groups/${groupId}/removeperson/${personId}`,
  });
}

export function addGroup(onCreated) {
  window.CRM.promptAction(
    i18next.t("Add a Group Name"),
    (groupName) => {
      if (!groupName) {
        return;
      }
      window.CRM.APIRequest({
        method: "POST",
        path: "groups/",
        data: JSON.stringify({ groupName }),
      }).done((group) => {
        if (typeof window.CRM.cartManager?.refreshCartCount === "function") {
          window.CRM.cartManager.refreshCartCount();
        }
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
