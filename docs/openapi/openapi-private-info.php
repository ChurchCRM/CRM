<?php

/**
 * @OA\Info(
 *     title="ChurchCRM Private API",
 *     version="__CHURCHCRM_VERSION__",
 *     description="Authenticated REST API for ChurchCRM. All endpoints require an API key passed via the x-api-key header. Obtain your API key from Profile → API Key inside the application, or via POST /api/public/user/login. Many endpoints require specific role permissions beyond basic authentication. Paths are site paths from the install root.",
 *     @OA\Contact(name="ChurchCRM", email="info@churchcrm.io", url="https://churchcrm.io"),
 *     @OA\License(name="MIT", url="https://opensource.org/licenses/MIT")
 * )
 *
 * @OA\Server(
 *     url="{scheme}://{host}{basePath}",
 *     description="ChurchCRM install root. Join this URL with a path to get the request URL.",
 *     @OA\ServerVariable(serverVariable="scheme", enum={"https","http"}, default="https", description="Protocol (https for production, http for local)"),
 *     @OA\ServerVariable(serverVariable="host", default="your-server.com", description="Your ChurchCRM server hostname"),
 *     @OA\ServerVariable(serverVariable="basePath", default="", description="Install path. Empty when ChurchCRM is at the domain root, or /churchcrm for a subdirectory install.")
 * )
 * @OA\Server(url="http://localhost/churchcrm", description="Local development at /churchcrm")
 *
 * @OA\SecurityScheme(
 *     securityScheme="ApiKeyAuth",
 *     type="apiKey",
 *     in="header",
 *     name="x-api-key",
 *     description="API key obtained from Profile → API Key in ChurchCRM, or via POST /api/public/user/login"
 * )
 *
 * @OA\Tag(name="Calendar", description="Calendar and event management")
 * @OA\Tag(name="Places", description="Place management (places.manage permission required)")
 * @OA\Tag(name="People", description="Person records")
 * @OA\Tag(name="Families", description="Family records")
 * @OA\Tag(name="Groups", description="Group management")
 * @OA\Tag(name="Properties", description="Custom person and family properties")
 * @OA\Tag(name="Finance", description="Deposits and payments (Finance role required)")
 * @OA\Tag(name="Users", description="User settings and API key management")
 * @OA\Tag(name="2FA", description="Two-factor authentication setup")
 * @OA\Tag(name="System", description="System configuration and notifications")
 * @OA\Tag(name="Admin", description="Administration operations (Admin role required)")
 * @OA\Tag(name="Cart", description="Selection cart for bulk operations")
 * @OA\Tag(name="Search", description="Global search")
 * @OA\Tag(name="Map", description="Geographic map data")
 * @OA\Tag(name="Kiosk", description="Kiosk device management (Admin role required)")
 * @OA\Tag(name="Plugins", description="Plugin management (Admin role required)")
 * @OA\Tag(name="Volunteer", description="Volunteer Management: ministries, teams, positions and schedules")
 */

/**
 * @OA\Schema(
 *     schema="Person",
 *     type="object",
 *     description="A person record as returned by GET /person/{personId} (Person::exportTo('JSON') plus computed fields). Keys use the Propel PHP names. Related objects (e.g. Family) are embedded when the person has them.",
 *     @OA\Property(property="Id", type="integer", example=42),
 *     @OA\Property(property="Title", type="string", nullable=true, example="Mr."),
 *     @OA\Property(property="FirstName", type="string", example="John"),
 *     @OA\Property(property="MiddleName", type="string", nullable=true),
 *     @OA\Property(property="LastName", type="string", example="Doe"),
 *     @OA\Property(property="Suffix", type="string", nullable=true),
 *     @OA\Property(property="Address1", type="string", nullable=true),
 *     @OA\Property(property="Address2", type="string", nullable=true),
 *     @OA\Property(property="City", type="string", nullable=true),
 *     @OA\Property(property="State", type="string", nullable=true),
 *     @OA\Property(property="Zip", type="string", nullable=true),
 *     @OA\Property(property="Country", type="string", nullable=true),
 *     @OA\Property(property="HomePhone", type="string", nullable=true),
 *     @OA\Property(property="WorkPhone", type="string", nullable=true),
 *     @OA\Property(property="CellPhone", type="string", nullable=true),
 *     @OA\Property(property="Email", type="string", nullable=true),
 *     @OA\Property(property="WorkEmail", type="string", nullable=true),
 *     @OA\Property(property="BirthMonth", type="integer", description="0 when unknown"),
 *     @OA\Property(property="BirthDay", type="integer", description="0 when unknown"),
 *     @OA\Property(property="BirthYear", type="integer", nullable=true),
 *     @OA\Property(property="MembershipDate", type="string", format="date", nullable=true),
 *     @OA\Property(property="DateDeceased", type="string", format="date", nullable=true),
 *     @OA\Property(property="Gender", type="integer", description="0 = unknown, 1 = male, 2 = female"),
 *     @OA\Property(property="FmrId", type="integer", description="Family role ID"),
 *     @OA\Property(property="ClsId", type="integer", description="Classification ID"),
 *     @OA\Property(property="FamId", type="integer", description="Family ID; 0 when the person has no family"),
 *     @OA\Property(property="Envelope", type="integer", nullable=true),
 *     @OA\Property(property="DateLastEdited", type="string", format="date-time", nullable=true),
 *     @OA\Property(property="DateEntered", type="string", format="date-time"),
 *     @OA\Property(property="EnteredBy", type="integer"),
 *     @OA\Property(property="EditedBy", type="integer", nullable=true),
 *     @OA\Property(property="FriendDate", type="string", format="date", nullable=true),
 *     @OA\Property(property="Flags", type="integer"),
 *     @OA\Property(property="Facebook", type="string", nullable=true),
 *     @OA\Property(property="Twitter", type="string", nullable=true),
 *     @OA\Property(property="LinkedIn", type="string", nullable=true),
 *     @OA\Property(property="DateDeactivated", type="string", format="date", nullable=true, description="Empty/null for an active person"),
 *     @OA\Property(property="NeedsReview", type="boolean"),
 *     @OA\Property(property="Address", type="string", description="Computed one-line address (falls back to the family address)"),
 *     @OA\Property(property="FullName", type="string", description="Computed display name"),
 *     @OA\Property(property="HasPhoto", type="boolean", description="True when a photo has been uploaded"),
 *     @OA\Property(property="Family", ref="#/components/schemas/Family", description="Embedded family, present when FamId > 0"),
 *     @OA\Property(property="singlePersonCustom", type="object", additionalProperties=true, description="Custom field values the caller is allowed to see, keyed by custom field")
 * )
 *
 * @OA\Schema(
 *     schema="Family",
 *     type="object",
 *     description="A family record as returned by GET /family/{familyId} (Family::toArray()). Keys use the Propel PHP names. ScanCheck, ScanCredit and Envelope are only returned to users with the Finance role.",
 *     @OA\Property(property="Id", type="integer", example=7),
 *     @OA\Property(property="Name", type="string", example="Doe"),
 *     @OA\Property(property="Address1", type="string", nullable=true),
 *     @OA\Property(property="Address2", type="string", nullable=true),
 *     @OA\Property(property="City", type="string", nullable=true),
 *     @OA\Property(property="State", type="string", nullable=true),
 *     @OA\Property(property="Zip", type="string", nullable=true),
 *     @OA\Property(property="Country", type="string", nullable=true),
 *     @OA\Property(property="SecondAddress1", type="string", nullable=true),
 *     @OA\Property(property="SecondAddress2", type="string", nullable=true),
 *     @OA\Property(property="SecondCity", type="string", nullable=true),
 *     @OA\Property(property="SecondState", type="string", nullable=true),
 *     @OA\Property(property="SecondZip", type="string", nullable=true),
 *     @OA\Property(property="SecondCountry", type="string", nullable=true),
 *     @OA\Property(property="SecondIsMailing", type="boolean"),
 *     @OA\Property(property="HomePhone", type="string", nullable=true),
 *     @OA\Property(property="Weddingdate", type="string", format="date", nullable=true),
 *     @OA\Property(property="DateEntered", type="string", format="date-time", nullable=true),
 *     @OA\Property(property="DateLastEdited", type="string", format="date-time", nullable=true),
 *     @OA\Property(property="EnteredBy", type="integer", nullable=true),
 *     @OA\Property(property="EditedBy", type="integer", nullable=true),
 *     @OA\Property(property="ScanCheck", type="string", nullable=true, description="Finance role only"),
 *     @OA\Property(property="ScanCredit", type="string", nullable=true, description="Finance role only"),
 *     @OA\Property(property="SendNewsletter", type="string", nullable=true),
 *     @OA\Property(property="DateDeactivated", type="string", format="date", nullable=true, description="Empty/null for an active family"),
 *     @OA\Property(property="Latitude", type="number", format="double", nullable=true),
 *     @OA\Property(property="Longitude", type="number", format="double", nullable=true),
 *     @OA\Property(property="Envelope", type="integer", nullable=true, description="Finance role only"),
 *     @OA\Property(property="NeedsReview", type="boolean"),
 *     @OA\Property(property="Address", type="string", description="Primary address, one line"),
 *     @OA\Property(property="FamilyString", type="string", description="Display string for the family"),
 *     @OA\Property(property="HasSecondAddress", type="boolean"),
 *     @OA\Property(property="SecondAddressIsMailing", type="boolean"),
 *     @OA\Property(property="SecondAddress", type="string", description="Second address, one line"),
 *     @OA\Property(property="MailingAddressLines", type="string", description="Resolved mailing address, one line"),
 *     @OA\Property(
 *         property="MailingAddress",
 *         type="object",
 *         description="Resolved mailing address parts",
 *         @OA\Property(property="Address1", type="string"),
 *         @OA\Property(property="Address2", type="string"),
 *         @OA\Property(property="City", type="string"),
 *         @OA\Property(property="State", type="string"),
 *         @OA\Property(property="Zip", type="string"),
 *         @OA\Property(property="Country", type="string")
 *     )
 * )
 *
 * @OA\Schema(
 *     schema="Group",
 *     type="object",
 *     description="A group record as returned by Group::toArray(). List endpoints (GET /groups/) also include computed fields (groupType, viewUri, memberCount, roles, ministryId, ministryName).",
 *     @OA\Property(property="Id", type="integer", example=3),
 *     @OA\Property(property="Type", type="integer", description="Group type option ID from list_lst (lst_ID = 3)"),
 *     @OA\Property(property="RoleListId", type="integer", description="Role list ID (lst_ID)"),
 *     @OA\Property(property="DefaultRole", type="integer", description="Default role option ID"),
 *     @OA\Property(property="Name", type="string", example="Youth Group"),
 *     @OA\Property(property="Description", type="string", nullable=true),
 *     @OA\Property(property="HasSpecialProps", type="boolean", nullable=true),
 *     @OA\Property(property="Active", type="boolean"),
 *     @OA\Property(property="IncludeInEmailExport", type="boolean"),
 *     @OA\Property(property="MinistryId", type="integer", nullable=true, description="Owning volunteer ministry ID (NULL for ordinary groups)"),
 *     @OA\Property(property="groupType", type="string", nullable=true, description="Resolved group type name (included on list responses)"),
 *     @OA\Property(property="viewUri", type="string", nullable=true, description="Application URL for the group (included on list responses)"),
 *     @OA\Property(property="memberCount", type="integer", nullable=true, description="Number of members (included on list responses)"),
 *     @OA\Property(property="roles", type="array", nullable=true, @OA\Items(type="string"), description="Role names for the group (included on list responses)"),
 *     @OA\Property(property="ministryId", type="integer", nullable=true, description="Owning volunteer ministry ID (included on list responses)"),
 *     @OA\Property(property="ministryName", type="string", nullable=true, description="Owning volunteer ministry name (included on list responses)")
 * )
 *
 * @OA\Schema(
 *     schema="Event",
 *     type="object",
 *     description="A calendar event record as returned by Event::toArray()/toJSON().",
 *     @OA\Property(property="Id", type="integer", example=1),
 *     @OA\Property(property="Type", type="integer", nullable=true, description="Event type ID"),
 *     @OA\Property(property="Title", type="string", example="Sunday Service"),
 *     @OA\Property(property="Desc", type="string", nullable=true),
 *     @OA\Property(property="Text", type="string", nullable=true),
 *     @OA\Property(property="Start", type="string", format="date-time"),
 *     @OA\Property(property="End", type="string", format="date-time"),
 *     @OA\Property(property="InActive", type="integer", description="0 = active, 1 = inactive"),
 *     @OA\Property(property="LocationId", type="integer", nullable=true, description="Place from /api/locations, or 0 for none"),
 *     @OA\Property(property="Room", type="string", nullable=true, description="Room inside the place"),
 *     @OA\Property(property="PrimaryContactPersonId", type="integer", nullable=true),
 *     @OA\Property(property="SecondaryContactPersonId", type="integer", nullable=true),
 *     @OA\Property(property="MinistryId", type="integer", nullable=true, description="Owning volunteer ministry, or null"),
 *     @OA\Property(property="URL", type="string", nullable=true, description="Event link, such as a livestream"),
 *     @OA\Property(property="PlaceName", type="string", nullable=true, description="Place name, or empty (included on single-event GET)"),
 *     @OA\Property(property="PlaceLabel", type="string", nullable=true, description="Place name and room, or empty (included on single-event GET)"),
 *     @OA\Property(property="MinistryName", type="string", nullable=true, description="Owning volunteer ministry name, or null (included on single-event GET)"),
 *     @OA\Property(property="LinkedGroupId", type="integer", nullable=true, description="First linked group ID, or 0 (included on single-event GET)"),
 *     @OA\Property(
 *         property="Groups",
 *         type="array",
 *         nullable=true,
 *         description="Linked groups (included on list GET /events)",
 *         @OA\Items(
 *             type="object",
 *             @OA\Property(property="Id", type="integer"),
 *             @OA\Property(property="Name", type="string")
 *         )
 *     )
 * )
 *
 * @OA\Schema(
 *     schema="Deposit",
 *     type="object",
 *     description="A finance deposit record as returned by Deposit::toArray().",
 *     @OA\Property(property="Id", type="integer", example=1),
 *     @OA\Property(property="Date", type="string", format="date", nullable=true),
 *     @OA\Property(property="Comment", type="string", nullable=true),
 *     @OA\Property(property="Enteredby", type="integer", nullable=true, description="Person ID of the user who created the deposit"),
 *     @OA\Property(property="Closed", type="boolean"),
 *     @OA\Property(property="Type", type="string", enum={"Bank","CreditCard","BankDraft"}, example="Bank")
 * )
 *
 * @OA\Schema(
 *     schema="Payment",
 *     type="object",
 *     description="A pledge or payment row as returned by FinancialService::getPayments().",
 *     @OA\Property(property="FormattedFY", type="string", example="2026/2027"),
 *     @OA\Property(property="GroupKey", type="string"),
 *     @OA\Property(property="Amount", type="string", nullable=true, example="100.00"),
 *     @OA\Property(property="Amount_formatted", type="string", example="$100.00"),
 *     @OA\Property(property="Nondeductible", type="string", example="0.00"),
 *     @OA\Property(property="Nondeductible_formatted", type="string", example="$0.00"),
 *     @OA\Property(property="Schedule", type="string", nullable=true, enum={"Weekly","Monthly","Quarterly","Once","Other"}),
 *     @OA\Property(property="Method", type="string", nullable=true, enum={"CREDITCARD","CHECK","CASH","BANKDRAFT","TRANSFER","NONCASH"}),
 *     @OA\Property(property="TransferReference", type="string", nullable=true),
 *     @OA\Property(property="Comment", type="string", nullable=true),
 *     @OA\Property(property="PledgeOrPayment", type="string", enum={"Pledge","Payment"}),
 *     @OA\Property(property="Date", type="string", format="date", nullable=true),
 *     @OA\Property(property="DateLastEdited", type="string", format="date"),
 *     @OA\Property(property="EditedBy", type="string"),
 *     @OA\Property(property="Fund", type="string")
 * )
 *
 * @OA\Schema(
 *     schema="DepositPaymentItem",
 *     type="object",
 *     description="A grouped Pledge row as returned by DepositService::getDepositItemsByType() for GET /deposits/{id}/payments.",
 *     @OA\Property(property="Id", type="integer", example=1),
 *     @OA\Property(property="FamId", type="integer", nullable=true),
 *     @OA\Property(property="PerId", type="integer", nullable=true),
 *     @OA\Property(property="FyId", type="integer", nullable=true),
 *     @OA\Property(property="Date", type="string", format="date", nullable=true),
 *     @OA\Property(property="Amount", type="string", nullable=true, example="100.00"),
 *     @OA\Property(property="InstallmentAmount", type="string", nullable=true, example="25.00"),
 *     @OA\Property(property="FirstInstallment", type="string", format="date", nullable=true),
 *     @OA\Property(property="LastInstallment", type="string", format="date", nullable=true),
 *     @OA\Property(property="Schedule", type="string", nullable=true, enum={"Weekly","Monthly","Quarterly","Once","Other"}),
 *     @OA\Property(property="Method", type="string", nullable=true, enum={"CREDITCARD","CHECK","CASH","BANKDRAFT","TRANSFER","NONCASH"}),
 *     @OA\Property(property="Comment", type="string", nullable=true),
 *     @OA\Property(property="DateLastEdited", type="string", format="date"),
 *     @OA\Property(property="EditedBy", type="integer", description="Person ID of the user who last edited the row"),
 *     @OA\Property(property="PledgeOrPayment", type="string", enum={"Pledge","Payment"}),
 *     @OA\Property(property="FundId", type="integer", nullable=true),
 *     @OA\Property(property="DepId", type="integer", nullable=true),
 *     @OA\Property(property="CheckNo", type="integer", nullable=true),
 *     @OA\Property(property="TransferReference", type="string", nullable=true),
 *     @OA\Property(property="Problem", type="boolean", nullable=true),
 *     @OA\Property(property="ScanString", type="string", nullable=true),
 *     @OA\Property(property="AutId", type="integer"),
 *     @OA\Property(property="AutCleared", type="boolean"),
 *     @OA\Property(property="AutResultId", type="integer"),
 *     @OA\Property(property="Nondeductible", type="string", example="0.00"),
 *     @OA\Property(property="GroupKey", type="string"),
 *     @OA\Property(property="ImportBatchId", type="integer", nullable=true),
 *     @OA\Property(property="FamilyString", type="string", nullable=true),
 *     @OA\Property(property="sumAmount", type="string", nullable=true, example="100.00"),
 *     @OA\Property(property="sumAmount_formatted", type="string", example="$100.00"),
 *     @OA\Property(property="FundName", type="string", nullable=true),
 *     @OA\Property(property="PaymentFlagged", type="boolean")
 * )
 */
