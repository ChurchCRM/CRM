/**
 * Kiosk TypeScript Type Definitions
 */

export interface CheckinByPerson {
  Id: number;
  FirstName: string;
  LastName: string;
  hasPhoto: boolean;
  isGuardian?: boolean;
}

export interface PersonAllergy {
  hasAllergy: boolean;
  note: string;
}

export interface ClassMember {
  displayName: string;
  firstName: string;
  classRole: string;
  personId: number;
  status: number;
  gender: number;
  hasPhoto: boolean;
  age: number | null;
  birthdayThisMonth: boolean;
  birthdayUpcoming: boolean;
  birthdayRecent: boolean;
  birthdayToday: boolean;
  birthDay: number | null;
  birthMonth: number | null;
  familyId: number | null;
  checkedInBy?: CheckinByPerson | null;
  /** True for walk-in guests registered directly on the kiosk */
  isGuest?: boolean;
  allergy?: PersonAllergy | null;
}

export interface PersonApiData {
  Id: number;
  FirstName: string;
  LastName: string;
  RoleName: string;
  status: number;
  Gender: number;
  hasPhoto: boolean;
  age: number | null;
  birthdayThisMonth: boolean;
  birthdayUpcoming: boolean;
  birthdayRecent: boolean;
  birthdayToday: boolean;
  birthDay: number | null;
  birthMonth: number | null;
  familyId: number | null;
  checkedInBy?: CheckinByPerson | null;
  /** True for walk-in guests registered directly on the kiosk */
  isGuest?: boolean;
  allergy?: PersonAllergy | null;
}

/** API response shape for POST /kiosk/device/registerGuest */
export interface RegisterGuestResponse {
  Id: number;
  FirstName: string;
  LastName: string;
  Gender: number;
  age: number | null;
  hasPhoto: boolean;
  isGuest: boolean;
  familyId: number | null;
  status: number;
}

export interface ActiveClassMembersResponse {
  People: PersonApiData[];
  GroupName?: string;
  notificationsEnabled?: boolean;
}

export interface HeartbeatResponse {
  Assignment: string;
  Commands?: string;
  Name: string;
  Accepted: boolean;
}

export interface KioskAssignment {
  AssignmentType: number;
  EventId: number;
  Event: {
    Title: string;
    Start: string;
    End: string;
    /** Server-computed: event start − 1 hour, ISO 8601 with sTimeZone offset.
     *  Marks when the kiosk transitions from countdown to active check-in. */
    CheckInOpensAt?: string;
    GroupId?: number;
  };
}

export interface AjaxOptions {
  method?: string;
  path: string;
  data?: string;
  url?: string;
  dataType?: string;
  contentType?: string;
}

/** A family member selectable in the "Check-in By" / "Check-out By" modal.
 * Structurally identical to CheckinByPerson — aliased to avoid drift. */
export type FamilyMember = CheckinByPerson;

export interface FamilyMembersResponse {
  members: FamilyMember[];
}

export interface KioskJSOM {
  notificationsEnabled: boolean;
  checkinByEnabled: boolean;
  escapeHtml: (text: string | null | undefined) => string;
  APIRequest: (options: AjaxOptions) => JQuery.jqXHR;
  getPhotoUrl: (personId: number) => string;
  renderClassMember: (classMember: ClassMember) => void;
  updateMemberCounts: () => void;
  renderBirthdaySection: (birthdayPeople: ClassMember[]) => void;
  renderBirthdayCard: (person: ClassMember, monthNames: string[], cardType: string) => JQuery;
  updateActiveClassMembers: () => void;
  renderNoMembersMessage: () => string;
  renderErrorMessage: (message: string, statusCode?: number) => string;
  heartbeat: () => void;
  renderCountdown: (eventStart: moment.Moment, eventTitle: string, kioskName: string) => string;
  renderEventEnded: (eventTitle: string) => string;
  startCountdown: (eventStart: moment.Moment) => void;
  renderStatusCard: (
    statusType: string,
    iconClass: string,
    title: string,
    kioskName: string,
    bodyContent: string | null,
  ) => string;
  getFamilyPhotoUrl: (childPersonId: number, memberId: number) => string;
  updateCheckinByLine: (childPersonId: number, checker: CheckinByPerson | null) => void;
  checkInPerson: (personId: number) => void;
  checkOutPerson: (personId: number) => void;
  checkOutAll: () => void;
  alertAll: () => void;
  setCheckedOut: (personId: number) => void;
  setCheckedIn: (personId: number) => void;
  triggerNotification: (personId: number) => void;
  showKioskNotification: (message: string, type: string) => void;
  enterFullScreen: () => void;
  exitFullScreen: () => void;
  displayPersonInfo: (personId: number) => void;
  startEventLoop: () => void;
  stopEventLoop: () => void;
  setCheckinByEnabled: (enabled: boolean) => void;
  resolveCheckinByModal: (checkedByPersonId: number | null) => void;
  cancelCheckinByModal: () => void;
  scheduleNextRefresh: (delayMs?: number) => void;
  showGuestRegistrationModal: () => void;
  submitGuestRegistration: () => void;
}
