--
-- Table structure for table `version_ver`
--

CREATE TABLE `version_ver` (
  `ver_ID` mediumint(9) unsigned NOT NULL auto_increment,
  `ver_version` varchar(50) NOT NULL default '',
  `ver_update_start` datetime default NULL,
  `ver_update_end` datetime default NULL,
  PRIMARY KEY  (`ver_ID`),
  UNIQUE KEY `ver_version` (`ver_version`)
) ENGINE=InnoDB CHARACTER SET utf8 COLLATE utf8_unicode_ci  AUTO_INCREMENT=1 ;

-- --------------------------------------------------------

--
-- Table structure for table `config_cfg`
--

CREATE TABLE `config_cfg` (
  `cfg_name` varchar(50) NOT NULL default '',
  `cfg_value` text,
  PRIMARY KEY (`cfg_name`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- `src/mysql/upgrade/6.2.0.sql` to delete the deprecated config row.

--
-- Table structure for table `deposit_dep`
--

CREATE TABLE `deposit_dep` (
  `dep_ID` mediumint(9) unsigned NOT NULL auto_increment,
  `dep_Date` date default NULL,
  `dep_Comment` text,
  `dep_EnteredBy` mediumint(9) unsigned default NULL,
  `dep_Closed` tinyint(1) NOT NULL default '0',
  `dep_Type` enum('Bank','CreditCard','BankDraft') NOT NULL default 'Bank',
  PRIMARY KEY  (`dep_ID`),
  INDEX `idx_dep_Closed` (`dep_Closed`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci PACK_KEYS=0 AUTO_INCREMENT=1 ;

--
-- Dumping data for table `deposit_dep`
--

-- --------------------------------------------------------

--
-- Table structure for table `donationfund_fun`
--

CREATE TABLE `donationfund_fun` (
  `fun_ID` tinyint(3) NOT NULL auto_increment,
  `fun_Active` enum('true','false') NOT NULL default 'true',
  `fun_Name` varchar(30) default NULL,
  `fun_Description` varchar(100) default NULL,
  `fun_Order` int(11) NOT NULL DEFAULT 0,
  `fun_Category` varchar(50) default NULL,
  `import_batch_id` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY  (`fun_ID`),
  UNIQUE KEY `fun_Name_unique` (`fun_Name`),
  KEY `donationfund_fun_import_batch_idx` (`import_batch_id`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci  AUTO_INCREMENT=2 ;

--
-- Dumping data for table `donationfund_fun`
--

INSERT INTO `donationfund_fun` (`fun_ID`, `fun_Active`, `fun_Name`, `fun_Description`, `fun_Order`) VALUES
  (1, 'true', 'General Fund', 'General income for the operating budget', 1);

-- --------------------------------------------------------

--
-- Table structure for table `eventcountnames_evctnm`
--

CREATE TABLE `eventcountnames_evctnm` (
  `evctnm_countid` int(5) NOT NULL auto_increment,
  `evctnm_eventtypeid` INT NOT NULL,
  `evctnm_countname` varchar(20) NOT NULL default '',
  UNIQUE KEY `evctnm_countid` (`evctnm_countid`),
  UNIQUE KEY `evctnm_eventtypeid` (`evctnm_eventtypeid`,`evctnm_countname`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci  AUTO_INCREMENT=7 ;

--
-- Dumping data for table `eventcountnames_evctnm`
--

INSERT INTO `eventcountnames_evctnm` (`evctnm_countid`, `evctnm_eventtypeid`, `evctnm_countname`) VALUES
  (1, 1, 'Members'),
  (2, 1, 'Visitors'),
  (3, 2, 'Members'),
  (4, 2, 'Visitors');

-- --------------------------------------------------------

--
-- Table structure for table `eventcounts_evtcnt`
--

CREATE TABLE `eventcounts_evtcnt` (
  `evtcnt_eventid` INT NOT NULL,
  `evtcnt_countid` int(5) NOT NULL default '0',
  `evtcnt_countname` varchar(20) default NULL,
  `evtcnt_countcount` int(6) default NULL,
  `evtcnt_notes` varchar(20) default NULL,
  PRIMARY KEY  (`evtcnt_eventid`,`evtcnt_countid`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

--
-- Dumping data for table `eventcounts_evtcnt`
--

-- --------------------------------------------------------

--
-- Table structure for table `events_event`
--

CREATE TABLE `events_event` (
  `event_id` int(11) NOT NULL auto_increment,
  `event_type` INT DEFAULT NULL,
  `event_title` varchar(255) NOT NULL default '',
  `event_desc` varchar(255) default NULL,
  `event_text` text,
  `event_start` datetime NOT NULL,
  `event_end` datetime NOT NULL,
  `inactive` int(1) NOT NULL default '0',
  `location_id` INT DEFAULT NULL,
  `event_room` varchar(100) DEFAULT NULL,
  `primary_contact_person_id` MEDIUMINT(9) UNSIGNED DEFAULT NULL,
  `secondary_contact_person_id` MEDIUMINT(9) UNSIGNED DEFAULT NULL,
  -- Volunteer v2 (#9713, D9): optional owning volunteer ministry. The FOREIGN KEY is added
  -- further down, after volunteer_ministry_vmin is created — this table is declared long
  -- before it and MySQL will not accept a forward reference.
  `event_ministry_id` int(11) DEFAULT NULL,
  `event_offering_amount` decimal(10,2) DEFAULT NULL,
  `event_url` text,
  PRIMARY KEY  (`event_id`),
  KEY `event_ministry_idx` (`event_ministry_id`),
  KEY `events_event_type_idx` (`event_type`),
  KEY `events_event_location_idx` (`location_id`),
  KEY `events_event_primary_contact_idx` (`primary_contact_person_id`),
  KEY `events_event_secondary_contact_idx` (`secondary_contact_person_id`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci AUTO_INCREMENT=1;

--
-- Dumping data for table `events_event`
--

-- --------------------------------------------------------

--
-- Table structure for table `event_audience`
--

CREATE TABLE `event_audience` (
  `event_id` INT NOT NULL,
  `group_id` MEDIUMINT(8) UNSIGNED NOT NULL,
  PRIMARY KEY (`event_id`,`group_id`),
  KEY `event_audience_group_idx` (`group_id`)
) ENGINE=InnoDB CHARACTER SET utf8 COLLATE utf8_unicode_ci;

--
-- Table structure for table `event_attend`
--

CREATE TABLE `event_attend` (
  `attend_id` int(11) NOT NULL auto_increment,
  `event_id` INT NOT NULL,
  `person_id` MEDIUMINT(9) UNSIGNED NOT NULL,
  `checkin_date` datetime default NULL,
  `checkin_id` int(11) default NULL,
  `checkout_date` datetime default NULL,
  `checkout_id` int(11) default NULL,
  `import_batch_id` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY  (`attend_id`),
  UNIQUE KEY `event_id` (`event_id`,`person_id`),
  KEY `event_attend_import_batch_idx` (`import_batch_id`),
  KEY `event_attend_person_idx` (`person_id`),
  INDEX `idx_event_attend_checkout_checkin` (`checkout_date`,`checkin_date`)
) ENGINE=InnoDB CHARACTER SET utf8 COLLATE utf8_unicode_ci;

--
-- Dumping data for table `event_attend`
--

-- --------------------------------------------------------

--
-- Table structure for table `event_types`
--

CREATE TABLE `event_types` (
  `type_id` int(11) NOT NULL auto_increment,
  `type_name` varchar(255) NOT NULL default '',
  `type_defstarttime` time NOT NULL default '00:00:00',
  `type_defrecurtype` enum('none','weekly','monthly','yearly') NOT NULL default 'none',
  `type_defrecurDOW` enum('Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday') NOT NULL default 'Sunday',
  `type_defrecurDOM` char(2) NOT NULL default '0',
  `type_defrecurDOY` date NOT NULL default '2000-01-01',
  `type_active` int(1) NOT NULL default '1',
  `type_grpid` MEDIUMINT(8) UNSIGNED DEFAULT NULL,

  PRIMARY KEY  (`type_id`),
  KEY `event_types_group_idx` (`type_grpid`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci  AUTO_INCREMENT=3 ;

--
-- Dumping data for table `event_types`
--

INSERT INTO `event_types` (`type_id`, `type_name`, `type_defstarttime`, `type_defrecurtype`, `type_defrecurDOW`, `type_defrecurDOM`, `type_defrecurDOY`, `type_active`) VALUES
  (1, 'Church Service', '10:30:00', 'weekly', 'Sunday', '', '2016-01-01', 1),
  (2, 'Sunday School', '09:30:00', 'weekly', 'Sunday', '', '2016-01-01', 1),
  (3, 'Other', '00:00:00', 'none', 'Sunday', '', '2016-01-01', 1);

-- --------------------------------------------------------

CREATE TABLE `calendars` (
  `calendar_id` INT NOT NULL auto_increment,
  `name` VARCHAR(128) NOT NULL,
  `accesstoken` VARCHAR(255),
  `foregroundColor` VARCHAR(6),
  `backgroundColor` VARCHAR(6),
  -- The volunteer ministry this calendar belongs to, NULL for a church-wide
  -- calendar. The foreign key to `volunteer_ministry_vmin` is added by the
  -- Volunteer v2 schema, which creates that table (see
  -- mysql/upgrade/7.8.0-member-portal-calendars.sql).
  `ministry_id` INT NULL DEFAULT NULL,
  PRIMARY KEY (`calendar_id`),
  UNIQUE KEY `accesstoken` (`accesstoken`),
  KEY `calendars_ministry_idx` (`ministry_id`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

INSERT INTO `calendars` (`calendar_id`,`name`,`accesstoken`,`foregroundColor`,`backgroundColor`) VALUES
 (1,"Public Calendar",NULL,"FFFFFF","00AA00"),
 (2,"Private Calendar",NULL,"FFFFFF","0000AA");

-- A new install shows "Public Calendar" in the Member Portal; every other
-- calendar, and every system calendar, starts switched off (Member Portal,
-- #9866). An *upgrade* writes no row here, so an existing church falls back to
-- the code default of `aPortalCalendars` — an empty list, i.e. nothing is
-- shared with members until an administrator says so.
INSERT INTO `config_cfg` (`cfg_name`,`cfg_value`) VALUES
 ('aPortalCalendars','[{"type":"calendar","id":1}]'),
 ('iDoNotEmailPropertyId','4'),
 ('sAuthorizationMode','roles-only');

# This is a join-table to link an event with a calendar
CREATE TABLE `calendar_events` (
  `calendar_id` INT NOT NULL,
  `event_id` INT NOT NULL,
  PRIMARY KEY (`calendar_id`,`event_id`),
  KEY `calendar_events_event_idx` (`event_id`)
) ENGINE=InnoDB CHARACTER SET utf8 COLLATE utf8_unicode_ci;

--
-- Table structure for table `family_custom`
--

CREATE TABLE `family_custom` (
  `fam_ID` mediumint(9) unsigned NOT NULL,
  PRIMARY KEY  (`fam_ID`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

--
-- Dumping data for table `family_custom`
--

-- --------------------------------------------------------

--
-- Table structure for table `family_custom_master`
--

CREATE TABLE `family_custom_master` (
  `fam_custom_Order` smallint(6) NOT NULL default '0',
  `fam_custom_Field` varchar(5) NOT NULL default '',
  `fam_custom_Name` varchar(40) NOT NULL default '',
  `fam_custom_Special` mediumint(8) unsigned default NULL,
  `fam_custom_FieldSec` tinyint(4) NOT NULL default '1',
  `type_ID` tinyint(4) NOT NULL default '0'
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

--
-- Dumping data for table `family_custom_master`
--

-- --------------------------------------------------------

--
-- Table structure for table `family_fam`
--

CREATE TABLE `family_fam` (
  `fam_ID` mediumint(9) unsigned NOT NULL auto_increment,
  `fam_Name` varchar(50) default NULL,
  `fam_Address1` varchar(255) default NULL,
  `fam_Address2` varchar(255) default NULL,
  `fam_City` varchar(50) default NULL,
  `fam_State` varchar(50) default NULL,
  `fam_Zip` varchar(50) default NULL,
  `fam_Country` varchar(50) default NULL,
  `fam_SecondAddress1` varchar(255) default NULL,
  `fam_SecondAddress2` varchar(255) default NULL,
  `fam_SecondCity` varchar(50) default NULL,
  `fam_SecondState` varchar(50) default NULL,
  `fam_SecondZip` varchar(50) default NULL,
  `fam_SecondCountry` varchar(50) default NULL,
  `fam_SecondIsMailing` tinyint(1) unsigned NOT NULL default '0',
  `fam_HomePhone` varchar(30) default NULL,
  `fam_WeddingDate` date default NULL,
  `fam_DateEntered` datetime NOT NULL,
  `fam_DateLastEdited` datetime default NULL,
  `fam_EnteredBy` smallint(5) NOT NULL default '0',
  `fam_EditedBy` smallint(5) unsigned default '0',
  `fam_scanCheck` text,
  `fam_scanCredit` text,
  `fam_SendNewsLetter` enum('FALSE','TRUE') NOT NULL default 'FALSE',
  `fam_DateDeactivated` date default NULL,
  `fam_Latitude` double default NULL,
  `fam_Longitude` double default NULL,
  `fam_GeocodeTriedAt` timestamp NULL default NULL,
  `fam_Envelope` mediumint(9) NOT NULL default '0',
  `fam_NeedsReview` tinyint(1) unsigned NOT NULL default '0',
  `fam_ExternalID` varchar(50) default NULL,
  `fam_Guid` char(36) CHARACTER SET ascii DEFAULT NULL,
  `import_batch_id` int(10) unsigned DEFAULT NULL,
  `fam_DirectoryHideAddress` tinyint(1) unsigned NOT NULL default '0',
  `fam_DirectoryHideHomePhone` tinyint(1) unsigned NOT NULL default '0',
  PRIMARY KEY  (`fam_ID`),
  UNIQUE KEY `fam_guid_uidx` (`fam_Guid`),
  INDEX `idx_fam_ExternalID` (`fam_ExternalID`),
  KEY `family_fam_import_batch_idx` (`import_batch_id`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci AUTO_INCREMENT=1 ;

--
-- Dumping data for table `family_fam`
--

-- --------------------------------------------------------

--
-- Table structure for table `family_email_move_fem`
-- (member sign-in row 11: one row per family email moved to people, design 10.1)
--

CREATE TABLE `family_email_move_fem` (
  `fem_ID`           int(10) unsigned      NOT NULL AUTO_INCREMENT,
  `fem_fam_ID`       mediumint(9) unsigned NOT NULL,
  `fem_Email`        varchar(100)          NOT NULL,
  `fem_Outcome`      enum('pending','head','spouse','held','noted') NOT NULL DEFAULT 'pending',
  `fem_Reason`       enum('both_have_email','no_adult','other_person') DEFAULT NULL,
  `fem_per_ID`       mediumint(9) unsigned DEFAULT NULL,
  `fem_NeedsConfirm` tinyint(1) unsigned   NOT NULL DEFAULT 0,
  `fem_DateMoved`    datetime              NOT NULL,
  PRIMARY KEY (`fem_ID`),
  KEY `fem_fam_idx` (`fem_fam_ID`),
  KEY `fem_per_idx` (`fem_per_ID`),
  KEY `fem_outcome_idx` (`fem_Outcome`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `groupprop_master`
--

CREATE TABLE `groupprop_master` (
  `grp_ID` mediumint(9) unsigned NOT NULL default '0',
  `prop_ID` tinyint(3) unsigned NOT NULL default '0',
  `prop_Field` varchar(5) NOT NULL default '0',
  `prop_Name` varchar(40) default NULL,
  `prop_Description` varchar(60) default NULL,
  `type_ID` smallint(5) unsigned NOT NULL default '0',
  `prop_Special` mediumint(9) unsigned default NULL,
  `prop_PersonDisplay` enum('false','true') NOT NULL default 'false',
  `prop_pk` int unsigned NOT NULL AUTO_INCREMENT,
  PRIMARY KEY (`prop_pk`),
  KEY `groupprop_master_grp_idx` (`grp_ID`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci COMMENT='Group-specific properties order, name, description, type';

--
-- Dumping data for table `groupprop_master`
--

-- --------------------------------------------------------

--
-- Table structure for table `group_grp`
--

CREATE TABLE `group_grp` (
  `grp_ID` mediumint(8) unsigned NOT NULL auto_increment,
  `grp_Type` tinyint(4) NOT NULL default '0',
  `grp_RoleListID` mediumint(8) unsigned NOT NULL default '0',
  `grp_DefaultRole` mediumint(9) NOT NULL default '0',
  `grp_Name` varchar(50) NOT NULL default '',
  `grp_Description` text,
  `grp_hasSpecialProps` BOOLEAN NOT NULL default 0,
  `grp_active` BOOLEAN NOT NULL default 1,
  `grp_include_email_export` BOOLEAN NOT NULL default 1,
  `grp_ministry_id` int(11) default NULL,
  `import_batch_id` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY  (`grp_ID`),
  KEY `grp_ministry_idx` (`grp_ministry_id`),
  KEY `group_grp_import_batch_idx` (`import_batch_id`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci AUTO_INCREMENT=1 ;

--
-- Dumping data for table `group_grp`
--


-- --------------------------------------------------------

--
-- Table structure for table `list_lst`
--

CREATE TABLE `list_lst` (
  `lst_ID` mediumint(8) unsigned NOT NULL default '0',
  `lst_OptionID` mediumint(8) unsigned NOT NULL default '0',
  `lst_OptionSequence` tinyint(3) unsigned NOT NULL default '0',
  `lst_OptionName` varchar(50) NOT NULL default '',
  `import_batch_id` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`lst_ID`, `lst_OptionID`),
  KEY `list_lst_import_batch_idx` (`import_batch_id`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

--
-- Dumping data for table `list_lst`
--

INSERT INTO `list_lst` (`lst_ID`, `lst_OptionID`, `lst_OptionSequence`, `lst_OptionName`) VALUES
  (1, 1, 1, 'Member'),
  (1, 2, 2, 'Regular Attender'),
  (1, 3, 3, 'Guest'),
  (1, 5, 4, 'Non-Attender'),
  (1, 4, 5, 'Non-Attender (staff)'),
  (2, 1, 1, 'Head of Household'),
  (2, 2, 2, 'Spouse'),
  (2, 3, 3, 'Child'),
  (2, 4, 4, 'Other Relative'),
  (2, 5, 5, 'Non Relative'),
  (3, 1, 1, 'Ministry'),
  (3, 2, 2, 'Team'),
  (3, 3, 3, 'Bible Study'),
  (3, 4, 4, 'Sunday School Class'),
  (4, 1, 1, 'True / False'),
  (4, 2, 2, 'Date'),
  (4, 3, 3, 'Text Field (50 char)'),
  (4, 4, 4, 'Text Field (100 char)'),
  (4, 5, 5, 'Text Field (Long)'),
  (4, 6, 6, 'Year'),
  (4, 7, 7, 'Season'),
  (4, 8, 8, 'Number'),
  (4, 9, 9, 'Person from Group'),
  (4, 10, 10, 'Money'),
  (4, 11, 11, 'Phone Number'),
  (4, 12, 12, 'Custom Drop-Down List'),
  (5, 1, 1, 'bAll'),
  (5, 2, 2, 'bAdmin'),
  (5, 3, 3, 'bAddRecords'),
  (5, 4, 4, 'bEditRecords'),
  (5, 5, 5, 'bDeleteRecords'),
  (5, 7, 7, 'bManageGroups'),
  (5, 8, 8, 'bFinance'),
  (5, 9, 9, 'bNotes'),
  (6, 4, 1, 'Pre-K'),
  (6, 5, 2, 'Kindergarten'),
  (6, 6, 3, '1st'),
  (6, 7, 4, '2nd'),
  (6, 8, 5, '3rd'),
  (6, 9, 6, '4th'),
  (6, 10, 7, '5th'),
  (6, 11, 8, '6th'),
  (6, 12, 9, '7th'),
  (6, 13, 10, '8th'),
  (6, 14, 11, '9th'),
  (6, 15, 12, '10th'),
  (6, 16, 13, '11th'),
  (6, 17, 14, '12th'),
  (10, 1, 1, 'Teacher'),
  (10, 2, 2, 'Student'),
  (11, 1, 1, 'Member'),
  (12, 1, 1, 'Teacher'),
  (12, 2, 2, 'Student');

-- --------------------------------------------------------

--
-- Table structure for table `note_nte`
--

CREATE TABLE `note_nte` (
  `nte_ID` mediumint(8) unsigned NOT NULL auto_increment,
  `nte_per_ID` mediumint(8) unsigned default NULL,
  `nte_fam_ID` mediumint(8) unsigned default NULL,
  `nte_Private` mediumint(8) unsigned NOT NULL default '0',
  `nte_Text` text,
  `nte_DateEntered` datetime NOT NULL,
  `nte_DateLastEdited` datetime default NULL,
  `nte_EnteredBy` mediumint(8) NOT NULL default '0',
  `nte_EditedBy` mediumint(8) unsigned NOT NULL default '0',
  `nte_Type` varchar(50) DEFAULT NULL,
  PRIMARY KEY  (`nte_ID`),
  INDEX `idx_nte_per_ID` (`nte_per_ID`),
  INDEX `idx_nte_fam_ID` (`nte_fam_ID`),
  INDEX `idx_nte_EnteredBy` (`nte_EnteredBy`),
  INDEX `idx_nte_EditedBy` (`nte_EditedBy`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci AUTO_INCREMENT=1 ;

--
-- Dumping data for table `note_nte`
--

-- --------------------------------------------------------

--
-- Table structure for table `person2group2role_p2g2r`
--

CREATE TABLE `person2group2role_p2g2r` (
  `p2g2r_per_ID` mediumint(8) unsigned NOT NULL default '0',
  `p2g2r_grp_ID` mediumint(8) unsigned NOT NULL default '0',
  `p2g2r_rle_ID` mediumint(8) unsigned NOT NULL default '0',
  `import_batch_id` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY  (`p2g2r_per_ID`,`p2g2r_grp_ID`),
  KEY `p2g2r_per_ID` (`p2g2r_per_ID`,`p2g2r_grp_ID`,`p2g2r_rle_ID`),
  KEY `person2group2role_p2g2r_grp_idx` (`p2g2r_grp_ID`),
  KEY `person2group2role_p2g2r_import_batch_idx` (`import_batch_id`)
) ENGINE=InnoDB CHARACTER SET utf8 COLLATE utf8_unicode_ci;

--
-- Dumping data for table `person2group2role_p2g2r`
--

-- --------------------------------------------------------

--
-- Table structure for table `person_custom`
--

CREATE TABLE `person_custom` (
  `per_ID` mediumint(9) unsigned NOT NULL,
  PRIMARY KEY  (`per_ID`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

--
-- Dumping data for table `person_custom`
--

-- --------------------------------------------------------

--
-- Table structure for table `person_custom_master`
--

CREATE TABLE `person_custom_master` (
  `custom_Order` smallint(6) NOT NULL default '0',
  `custom_Field` varchar(5) NOT NULL default '',
  `custom_Name` varchar(40) NOT NULL default '',
  `custom_Special` mediumint(8) unsigned default NULL,
  `custom_FieldSec` tinyint(4) NOT NULL,
  `type_ID` tinyint(4) NOT NULL default '0',
  PRIMARY KEY (`custom_Field`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

--
-- Dumping data for table `person_custom_master`
--

-- --------------------------------------------------------

--
-- Table structure for table `person_per`
--

CREATE TABLE `person_per` (
  `per_ID` mediumint(9) unsigned NOT NULL auto_increment,
  `per_Title` varchar(50) default NULL,
  `per_FirstName` varchar(50) default NULL,
  `per_MiddleName` varchar(50) default NULL,
  `per_LastName` varchar(50) default NULL,
  `per_Suffix` varchar(50) default NULL,
  `per_Address1` varchar(50) default NULL,
  `per_Address2` varchar(50) default NULL,
  `per_City` varchar(50) default NULL,
  `per_State` varchar(50) default NULL,
  `per_Zip` varchar(50) default NULL,
  `per_Country` varchar(50) default NULL,
  `per_HomePhone` varchar(30) default NULL,
  `per_WorkPhone` varchar(30) default NULL,
  `per_CellPhone` varchar(30) default NULL,
  `per_Email` varchar(100) default NULL,
  `per_WorkEmail` varchar(50) default NULL,
  `per_BirthMonth` tinyint(3) unsigned NOT NULL default '0',
  `per_BirthDay` tinyint(3) unsigned NOT NULL default '0',
  `per_BirthYear` smallint(4) unsigned default NULL,
  `per_MembershipDate` date default NULL,
  `per_DateDeceased` date default NULL,
  `per_Gender` tinyint(1) unsigned NOT NULL default '0',
  `per_fmr_ID` tinyint(3) unsigned NOT NULL default '0',
  `per_cls_ID` tinyint(3) unsigned NOT NULL default '0',
  `per_fam_ID` mediumint(9) unsigned DEFAULT NULL,
  `per_Envelope` mediumint(9) default NULL,
  `per_DateLastEdited` datetime default NULL,
  `per_DateEntered` datetime NOT NULL,
  `per_EnteredBy` smallint(5)  NOT NULL default '0',
  `per_EditedBy` smallint(5) unsigned default '0',
  `per_FriendDate` date default NULL,
  `per_Flags` mediumint(9) NOT NULL default '0',
  `per_Facebook` varchar(50) default NULL,
  `per_Twitter` varchar(50) default NULL,
  `per_LinkedIn` varchar(50) default NULL,
  `per_DateDeactivated` date DEFAULT NULL,
  `per_NeedsReview` tinyint(1) unsigned NOT NULL default '0',
  `per_IsGuardian` tinyint(1) unsigned NOT NULL default '0',
  `per_grd_ID` mediumint(8) unsigned default NULL,
  `per_Latitude` double default NULL,
  `per_Longitude` double default NULL,
  `per_GeocodeTriedAt` timestamp NULL default NULL,
  `per_ExternalID` varchar(50) default NULL,
  `per_Guid` char(36) CHARACTER SET ascii DEFAULT NULL,
  `import_batch_id` int(10) unsigned DEFAULT NULL,
  `per_DirectoryOptOut` tinyint(1) unsigned NOT NULL default '0',
  `per_DirectoryHideAddress` tinyint(1) unsigned NOT NULL default '0',
  `per_DirectoryHideHomePhone` tinyint(1) unsigned NOT NULL default '0',
  `per_DirectoryHideCellPhone` tinyint(1) unsigned NOT NULL default '0',
  `per_DirectoryHideWorkPhone` tinyint(1) unsigned NOT NULL default '0',
  `per_DirectoryHideEmail` tinyint(1) unsigned NOT NULL default '0',
  `per_DirectoryHideWorkEmail` tinyint(1) unsigned NOT NULL default '0',
  `per_DirectoryHideBirthday` tinyint(1) unsigned NOT NULL default '0',
  `per_DirectoryHideWedding` tinyint(1) unsigned NOT NULL default '0',
  PRIMARY KEY  (`per_ID`),
  UNIQUE KEY `per_guid_uidx` (`per_Guid`),
  INDEX `idx_per_fam_ID` (`per_fam_ID`),
  INDEX `idx_per_cls_ID` (`per_cls_ID`),
  INDEX `idx_per_fmr_ID` (`per_fmr_ID`),
  INDEX `idx_per_grd_ID` (`per_grd_ID`),
  INDEX `idx_per_ExternalID` (`per_ExternalID`),
  INDEX `idx_per_Envelope` (`per_Envelope`),
  INDEX `idx_per_BirthDate` (`per_BirthMonth`, `per_BirthDay`),
  INDEX `idx_per_NeedsReview_EnteredBy` (`per_NeedsReview`, `per_EnteredBy`),
  KEY `person_per_import_batch_idx` (`import_batch_id`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci  AUTO_INCREMENT=2 ;

--
-- Dumping data for table `person_per`
--

INSERT INTO `person_per` (`per_ID`, `per_Title`, `per_FirstName`, `per_MiddleName`, `per_LastName`, `per_Suffix`, `per_Address1`, `per_Address2`, `per_City`, `per_State`, `per_Zip`, `per_Country`, `per_HomePhone`, `per_WorkPhone`, `per_CellPhone`, `per_Email`, `per_WorkEmail`, `per_BirthMonth`, `per_BirthDay`, `per_BirthYear`, `per_MembershipDate`, `per_Gender`, `per_fmr_ID`, `per_cls_ID`, `per_fam_ID`, `per_Envelope`, `per_DateLastEdited`, `per_DateEntered`, `per_EnteredBy`, `per_EditedBy`, `per_FriendDate`, `per_Flags`) VALUES
  (1, NULL, 'Church', NULL, 'Admin', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 0, 0, 0000, NULL, 0, 0, 0, NULL, NULL, NULL, '2004-08-25 18:00:00', 1, 0, NULL, 0);

-- --------------------------------------------------------

--
-- Table structure for table `pledge_plg`
--

-- install-only: #14521 adds the giving foreign keys to existing installs
CREATE TABLE `pledge_plg` (
  `plg_plgID` mediumint(9) NOT NULL auto_increment,
  `plg_FamID` mediumint(9) unsigned default NULL,
  `plg_PerID` mediumint(9) unsigned default NULL,
  `plg_FYID` mediumint(9) default NULL,
  `plg_date` date default NULL,
  `plg_amount` decimal(8,2) default NULL,
  `plg_installment_amount` decimal(8,2) DEFAULT NULL,
  `plg_first_installment` date DEFAULT NULL,
  `plg_last_installment` date DEFAULT NULL,
  `plg_schedule` enum('Weekly', 'Monthly','Quarterly','Once','Other') default NULL,
  `plg_method` enum('CREDITCARD','CHECK','CASH','BANKDRAFT','TRANSFER','NONCASH') default NULL,
  `plg_comment` text,
  `plg_DateLastEdited` date NOT NULL default '2016-01-01',
  `plg_EditedBy` mediumint(9) NOT NULL default '0',
  `plg_PledgeOrPayment` enum('Pledge','Payment') NOT NULL default 'Pledge',
  `plg_fundID` tinyint(3) default NULL,
  `plg_depID` mediumint(9) unsigned default NULL,
  `plg_CheckNo` bigint(16) unsigned default NULL,
  `plg_TransferReference` varchar(255) DEFAULT NULL,
  `plg_Problem` tinyint(1) default NULL,
  `plg_scanString` text,
  `plg_aut_ID` mediumint(9) NOT NULL default '0',
  `plg_aut_Cleared` tinyint(1) NOT NULL default '0',
  `plg_aut_ResultID` mediumint(9) NOT NULL default '0',
  `plg_NonDeductible` decimal(8,2) NOT NULL,
  `plg_GroupKey` VARCHAR( 64 ) NOT NULL,
  `import_batch_id` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY  (`plg_plgID`),
  INDEX `idx_plg_FamID` (`plg_FamID`),
  INDEX `idx_plg_FYID` (`plg_FYID`),
  INDEX `idx_plg_fundID` (`plg_fundID`),
  INDEX `idx_plg_depID` (`plg_depID`),
  INDEX `idx_plg_PerID` (`plg_PerID`),
  INDEX `idx_plg_GroupKey` (`plg_GroupKey`),
  KEY `pledge_plg_import_batch_idx` (`import_batch_id`),
  CONSTRAINT `fk_plg_family` FOREIGN KEY (`plg_FamID`) REFERENCES `family_fam` (`fam_ID`) ON DELETE RESTRICT,
  CONSTRAINT `fk_plg_donor` FOREIGN KEY (`plg_PerID`) REFERENCES `person_per` (`per_ID`) ON DELETE RESTRICT,
  CONSTRAINT `fk_plg_fund` FOREIGN KEY (`plg_fundID`) REFERENCES `donationfund_fun` (`fun_ID`) ON DELETE RESTRICT,
  CONSTRAINT `fk_plg_deposit` FOREIGN KEY (`plg_depID`) REFERENCES `deposit_dep` (`dep_ID`) ON DELETE RESTRICT
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci AUTO_INCREMENT=1 ;

--
-- Dumping data for table `pledge_plg`
--

-- --------------------------------------------------------

--
-- Table structure for table `propertytype_prt`
--

CREATE TABLE `propertytype_prt` (
  `prt_ID` mediumint(9) unsigned NOT NULL auto_increment,
  `prt_Class` varchar(10) NOT NULL default '',
  `prt_Name` varchar(50) NOT NULL default '',
  `prt_Description` text NOT NULL,
  PRIMARY KEY  (`prt_ID`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci  AUTO_INCREMENT=4 ;

--
-- Dumping data for table `propertytype_prt`
--

INSERT INTO `propertytype_prt` (`prt_ID`, `prt_Class`, `prt_Name`, `prt_Description`) VALUES
  (1, 'p', 'General', 'General Person Properties'),
  (2, 'f', 'General', 'General Family Properties'),
  (3, 'g', 'General', 'General Group Properties');

-- --------------------------------------------------------

--
-- Table structure for table `property_pro`
--

CREATE TABLE `property_pro` (
  `pro_ID` mediumint(8) unsigned NOT NULL auto_increment,
  `pro_Class` varchar(10) NOT NULL default '',
  `pro_prt_ID` mediumint(9) unsigned NOT NULL,
  `pro_Name` varchar(200) NOT NULL default '0',
  `pro_Description` text NOT NULL,
  `pro_Prompt` varchar(255) default NULL,
  `pro_Active` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY  (`pro_ID`),
  KEY `property_type_idx` (`pro_prt_ID`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci  AUTO_INCREMENT=11 ;

--
-- Dumping data for table `property_pro`
--

-- install-only: #12676
INSERT INTO `property_pro` (`pro_ID`, `pro_Class`, `pro_prt_ID`, `pro_Name`, `pro_Description`, `pro_Prompt`) VALUES
  (1, 'p', 1, 'Disabled', 'has a disability.', 'What is the nature of the disability?'),
  (2, 'f', 2, 'Single Parent', 'is a single-parent household.', ''),
  (3, 'g', 3, 'Youth', 'is youth-oriented.', ''),
  (4, 'p', 1, 'Do Not Email', 'does not receive email.', ''),
  (5, 'p', 1, 'Safeguarding Training Completed', 'has completed safeguarding training.', 'When was the training completed?'),
  (6, 'p', 1, 'Allergies', 'has allergies.', 'Which allergies?'),
  (7, 'f', 2, 'Hosts a Home Group', 'hosts a home group.', 'Which group?'),
  (8, 'f', 2, 'Foster Family', 'is a foster family.', ''),
  (9, 'f', 2, 'Needs Transportation', 'needs transportation to church.', 'Pickup notes?'),
  (10, 'f', 2, 'Blended Family', 'is a blended family.', '');

-- --------------------------------------------------------

--
-- Table structure for table `record2property_r2p`
--

CREATE TABLE `record2property_r2p` (
  `r2p_pro_ID` mediumint(8) unsigned NOT NULL default '0',
  `r2p_record_ID` mediumint(8) unsigned NOT NULL default '0',
  `r2p_Value` text NOT NULL,
  `import_batch_id` int(10) unsigned DEFAULT NULL,
  KEY `record2property_r2p_import_batch_idx` (`import_batch_id`),
  KEY `r2p_property_idx` (`r2p_pro_ID`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

--
-- Dumping data for table `record2property_r2p`
--

-- --------------------------------------------------------

--
-- Table structure for table `result_res`
--

CREATE TABLE `result_res` (
  `res_ID` mediumint(9) NOT NULL auto_increment,
  `res_echotype1` text NOT NULL,
  `res_echotype2` text NOT NULL,
  `res_echotype3` text NOT NULL,
  `res_authorization` text NOT NULL,
  `res_order_number` text NOT NULL,
  `res_reference` text NOT NULL,
  `res_status` text NOT NULL,
  `res_avs_result` text NOT NULL,
  `res_security_result` text NOT NULL,
  `res_mac` text NOT NULL,
  `res_decline_code` text NOT NULL,
  `res_tran_date` text NOT NULL,
  `res_merchant_name` text NOT NULL,
  `res_version` text NOT NULL,
  `res_EchoServer` text NOT NULL,
  PRIMARY KEY  (`res_ID`)
) ENGINE=InnoDB CHARACTER SET utf8 COLLATE utf8_unicode_ci AUTO_INCREMENT=1 ;

--
-- Dumping data for table `result_res`
--

-- --------------------------------------------------------

--
-- Table structure for table `userconfig_ucfg`
--

CREATE TABLE `userconfig_ucfg` (
  `ucfg_per_id` mediumint(9) unsigned NOT NULL,
  `ucfg_id` int(11) NOT NULL default '0',
  `ucfg_name` varchar(50) NOT NULL default '',
  `ucfg_value` text,
  `ucfg_type` enum('text','number','date','boolean','textarea') NOT NULL default 'text',
  `ucfg_tooltip` text NOT NULL,
  `ucfg_permission` enum('FALSE','TRUE') NOT NULL default 'FALSE',
  `ucfg_cat` varchar(20) NOT NULL,
  PRIMARY KEY  (`ucfg_per_id`,`ucfg_id`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE `userconfig_default` (
  `ucfg_id` int(11) NOT NULL default '0',
  `ucfg_name` varchar(50) NOT NULL default '',
  `ucfg_value` text,
  `ucfg_type` enum('text','number','date','boolean','textarea') NOT NULL default 'text',
  `ucfg_tooltip` text NOT NULL DEFAULT (''),
  `ucfg_permission` enum('FALSE','TRUE') NOT NULL default 'FALSE',
  `ucfg_cat` varchar(20) NOT NULL default '',
  PRIMARY KEY  (`ucfg_id`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

--
-- Dumping data for table `userconfig_ucfg`
--

INSERT INTO `userconfig_default` (`ucfg_id`, `ucfg_name`, `ucfg_value`, `ucfg_type`, `ucfg_tooltip`, `ucfg_permission`, `ucfg_cat`) VALUES
  (0, 'bEmailMailto', '1', 'boolean', 'User permission to send email via mailto: links', 'TRUE', ''),
  (10, 'bAddEvent', '0', 'boolean', 'Allow user to add new event', 'FALSE', 'SECURITY');

-- --------------------------------------------------------

--
-- Table structure for table `user_usr`
--

CREATE TABLE `user_usr` (
  `usr_per_ID` mediumint(9) unsigned NOT NULL default '0',
  `usr_Password` varchar(500) NOT NULL default '',
  `usr_NeedPasswordChange` tinyint(1) unsigned NOT NULL default '1',
  `usr_LastLogin` datetime NOT NULL default '2000-01-01 00:00:00',
  `usr_LoginCount` smallint(5) unsigned NOT NULL default '0',
  `usr_FailedLogins` tinyint(3) unsigned NOT NULL default '0',
  `usr_AddRecords` tinyint(1) unsigned NOT NULL default '0',
  `usr_EditRecords` tinyint(1) unsigned NOT NULL default '0',
  `usr_DeleteRecords` tinyint(1) unsigned NOT NULL default '0',
  `usr_ManageGroups` tinyint(1) unsigned NOT NULL default '0',
  `usr_Finance` tinyint(1) unsigned NOT NULL default '0',
  `usr_ManageFundraisers` tinyint(1) unsigned NOT NULL default '0',
  `usr_ManageMinistries` tinyint(1) unsigned NOT NULL default '0',
  `usr_ManageMyMinistries` tinyint(1) unsigned NOT NULL default '0',
  `usr_Notes` tinyint(1) unsigned NOT NULL default '0',
  `usr_Admin` tinyint(1) unsigned NOT NULL default '0',
  `usr_IsOwner` tinyint(1) unsigned NOT NULL default '0',
  `usr_SearchLimit` tinyint(4) default '10',
  `usr_Style` varchar(50) default 'Style.css',
  `usr_showPledges` tinyint(1) NOT NULL default '0',
  `usr_showPayments` tinyint(1) NOT NULL default '0',
  `usr_showSince` date NOT NULL default '2016-01-01',
  `usr_defaultFY` mediumint(9) NOT NULL default '10',
  `usr_currentDeposit` mediumint(9) NOT NULL default '0',
  `usr_UserName` varchar(50) default NULL,
  `usr_apiKey` VARCHAR(255) default NULL,
  `usr_apiKeyPrefix` VARCHAR(16) DEFAULT NULL,
  `usr_SearchFamily` tinyint(3) default NULL,
  `usr_TwoFactorAuthSecret` VARCHAR(255) NULL,
  `usr_TwoFactorAuthLastKeyTimestamp` INT NULL,
  `usr_TwoFactorAuthRecoveryCodes` TEXT NULL,
  `usr_TwoFactorAuthGracePeriodStart` TIMESTAMP NULL DEFAULT NULL,
  `usr_TwoFactorAuthRequired` tinyint(1) unsigned NOT NULL default '0',
  `usr_LastPortalActivity` datetime default NULL,
  `usr_PortalCalendarToken` VARCHAR(64) default NULL,
  `usr_PortalCalendarSelection` TEXT default NULL,
  PRIMARY KEY  (`usr_per_ID`),
  UNIQUE KEY `usr_UserName` (`usr_UserName`),
  UNIQUE KEY `usr_apiKey` (`usr_apiKey`),
  UNIQUE KEY `usr_PortalCalendarToken` (`usr_PortalCalendarToken`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

--
-- Dumping data for table `user_usr`
--

INSERT INTO `user_usr` (`usr_per_ID`, `usr_Password`, `usr_NeedPasswordChange`, `usr_LastLogin`,
                        `usr_LoginCount`, `usr_FailedLogins`, `usr_AddRecords`, `usr_EditRecords`, `usr_DeleteRecords`,
                        `usr_ManageGroups`, `usr_Finance`, `usr_Notes`, `usr_Admin`, `usr_IsOwner`,
                        `usr_SearchLimit`, `usr_Style`, `usr_showPledges`,
                        `usr_showPayments`, `usr_showSince`, `usr_defaultFY`, `usr_currentDeposit`, `usr_UserName`,
                        `usr_SearchFamily`)
VALUES
  (1, '$2y$12$oBq/URJVlaV58kIVAN9oHuDenAzFz8Xe1GneeFdIWEtNdclehz6Hu', 1, '2016-01-01 00:00:00', 0, 0, 0, 0, 0, 0, 0, 0, 0, 1, 10, 'skin-red', 0, 0, '2016-01-01', 10, 0, 'Admin', 0);

--
-- Table structure for table `user_settings`
--

CREATE TABLE `user_settings` (
  `user_id` mediumint(9) unsigned NOT NULL,
  `setting_name` varchar(50) NOT NULL,
  `setting_value` varchar(50) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `user_settings`
--

INSERT INTO `user_settings` (`user_id`, `setting_name`, `setting_value`) VALUES
(1, 'ui.style', 'auto');

--
-- Indexes for dumped tables
--

--
-- Indexes for table `user_settings`
--
ALTER TABLE `user_settings`
  ADD PRIMARY KEY (`user_id`,`setting_name`),
  ADD CONSTRAINT `fk_user_settings_user` FOREIGN KEY (`user_id`) REFERENCES `user_usr` (`usr_per_ID`) ON DELETE CASCADE;

-- --------------------------------------------------------

--
-- Table structure for table `whycame_why`
--

CREATE TABLE `whycame_why` (
  `why_ID` mediumint(9) NOT NULL auto_increment,
  `why_per_ID` mediumint(9) unsigned NOT NULL,
  `why_join` text NOT NULL,
  `why_come` text NOT NULL,
  `why_suggest` text NOT NULL,
  `why_hearOfUs` text NOT NULL,
  PRIMARY KEY  (`why_ID`),
  KEY `why_person_idx` (`why_per_ID`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci AUTO_INCREMENT=1 ;

--
-- Fundraiser support added 4/11/2009 Michael Wilt
--

CREATE TABLE `paddlenum_pn` (
  `pn_ID` mediumint(9) unsigned NOT NULL auto_increment,
  `pn_fr_ID` mediumint(9) unsigned NOT NULL,
  `pn_Num` mediumint(9) unsigned,
  `pn_per_ID` mediumint(9) unsigned DEFAULT NULL,
  PRIMARY KEY  (`pn_ID`),
  UNIQUE KEY `paddlenum_pn_fr_num_uidx` (`pn_fr_ID`, `pn_Num`),
  KEY `paddlenum_pn_pn_fr_ID_idx` (`pn_fr_ID`),
  KEY `paddlenum_pn_pn_per_ID_idx` (`pn_per_ID`)
) ENGINE=InnoDB CHARACTER SET utf8 COLLATE utf8_unicode_ci AUTO_INCREMENT=1 ;

CREATE TABLE `fundraiser_fr` (
  `fr_ID` mediumint(9) unsigned NOT NULL auto_increment,
  `fr_date` date default NULL,
  `fr_title` varchar(128) NOT NULL,
  `fr_description` text,
  `fr_EnteredBy` smallint(5) unsigned NOT NULL default '0',
  `fr_EnteredDate` date NOT NULL,
  `fr_EndDate` date NULL,
  `fr_Status` varchar(15) default 'Active',
  `fr_GoalAmount` decimal(10,2) NULL,
  `fr_Type` varchar(20) default 'Auction',
  `fr_fund_ID` tinyint(3) DEFAULT NULL,
  PRIMARY KEY  (`fr_ID`),
  UNIQUE KEY `fr_ID` (`fr_ID`),
  KEY `fundraiser_fr_fr_fund_ID_idx` (`fr_fund_ID`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci AUTO_INCREMENT=1 ;

CREATE TABLE `donateditem_di` (
  `di_ID` mediumint(9) unsigned NOT NULL auto_increment,
  `di_item` varchar(32) NOT NULL,
  `di_FR_ID` mediumint(9) unsigned NOT NULL,
  `di_donor_ID` mediumint(9) unsigned DEFAULT NULL,
  `di_buyer_ID` mediumint(9) unsigned DEFAULT NULL,
  `di_multibuy` smallint(1) NOT NULL default '0',
  `di_title` varchar(128) NOT NULL,
  `di_description` text,
  `di_sellprice` decimal(8,2) default NULL,
  `di_estprice` decimal(8,2) default NULL,
  `di_minimum` decimal(8,2) default NULL,
  `di_materialvalue` decimal(8,2) default NULL,
  `di_EnteredBy` smallint(5) unsigned NOT NULL default '0',
  `di_EnteredDate` date NOT NULL,
  `di_picture` text,
  PRIMARY KEY  (`di_ID`),
  KEY `donateditem_di_di_FR_ID_idx` (`di_FR_ID`),
  KEY `donateditem_di_di_donor_ID_idx` (`di_donor_ID`),
  KEY `donateditem_di_di_buyer_ID_idx` (`di_buyer_ID`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci AUTO_INCREMENT=1 ;

CREATE TABLE `multibuy_mb` (
  `mb_ID` mediumint(9) unsigned NOT NULL auto_increment,
  `mb_per_ID` mediumint(9) unsigned NOT NULL,
  `mb_item_ID` mediumint(9) unsigned NOT NULL,
  `mb_count` decimal(8,0) default NULL,
  PRIMARY KEY  (`mb_ID`),
  KEY `multibuy_mb_mb_per_ID_idx` (`mb_per_ID`),
  KEY `multibuy_mb_mb_item_ID_idx` (`mb_item_ID`)
) ENGINE=InnoDB CHARACTER SET utf8 COLLATE utf8_unicode_ci AUTO_INCREMENT=1 ;

ALTER TABLE `fundraiser_fr` ADD CONSTRAINT `fk_fr_fund` FOREIGN KEY (`fr_fund_ID`) REFERENCES `donationfund_fun` (`fun_ID`) ON DELETE RESTRICT;
ALTER TABLE `donateditem_di` ADD CONSTRAINT `fk_di_fundraiser` FOREIGN KEY (`di_FR_ID`) REFERENCES `fundraiser_fr` (`fr_ID`) ON DELETE RESTRICT;
ALTER TABLE `donateditem_di` ADD CONSTRAINT `fk_di_donor` FOREIGN KEY (`di_donor_ID`) REFERENCES `person_per` (`per_ID`) ON DELETE RESTRICT;
ALTER TABLE `donateditem_di` ADD CONSTRAINT `fk_di_buyer` FOREIGN KEY (`di_buyer_ID`) REFERENCES `person_per` (`per_ID`) ON DELETE RESTRICT;
ALTER TABLE `paddlenum_pn` ADD CONSTRAINT `fk_pn_fundraiser` FOREIGN KEY (`pn_fr_ID`) REFERENCES `fundraiser_fr` (`fr_ID`) ON DELETE RESTRICT;
ALTER TABLE `paddlenum_pn` ADD CONSTRAINT `fk_pn_person` FOREIGN KEY (`pn_per_ID`) REFERENCES `person_per` (`per_ID`) ON DELETE RESTRICT;
ALTER TABLE `multibuy_mb` ADD CONSTRAINT `fk_mb_person` FOREIGN KEY (`mb_per_ID`) REFERENCES `person_per` (`per_ID`) ON DELETE RESTRICT;
ALTER TABLE `multibuy_mb` ADD CONSTRAINT `fk_mb_item` FOREIGN KEY (`mb_item_ID`) REFERENCES `donateditem_di` (`di_ID`) ON DELETE RESTRICT;

CREATE TABLE `kioskdevice_kdev` (
  `kdev_ID` mediumint(9) unsigned NOT NULL AUTO_INCREMENT,
  `kdev_GUIDHash` char(64) DEFAULT NULL,
  `kdev_Name` varchar(50) DEFAULT NULL,
  `kdev_deviceType` mediumint(9) NOT NULL DEFAULT 0,
  `kdev_lastHeartbeat` TIMESTAMP,
  `kdev_Accepted` BOOLEAN,
  `kdev_PendingCommands` varchar(50),

  PRIMARY KEY  (`kdev_ID`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE `kioskassginment_kasm` (
  `kasm_ID` mediumint(9) unsigned NOT NULL AUTO_INCREMENT,
  `kasm_kdevId` MEDIUMINT(9) UNSIGNED NOT NULL,
  `kasm_AssignmentType` mediumint(9) DEFAULT NULL,
  `kasm_EventId` INT DEFAULT NULL,

  PRIMARY KEY  (`kasm_ID`),
  UNIQUE KEY `kasm_ID` (`kasm_ID`),
  KEY `kiosk_assignment_device_idx` (`kasm_kdevId`),
  KEY `kiosk_assignment_event_idx` (`kasm_EventId`)
) ENGINE=InnoDB CHARACTER SET utf8 COLLATE utf8_unicode_ci;

CREATE TABLE `tokens` (
  `token` VARCHAR(99) NOT NULL,
  `type` VARCHAR(50) NOT NULL,
  `reference_id` INT(9) NOT NULL,
  `valid_until_date` datetime NULL,
  `remainingUses` INT(2) NULL,
  PRIMARY KEY (`token`)
) ENGINE=InnoDB CHARACTER SET utf8 COLLATE utf8_unicode_ci;

CREATE TABLE `rate_limit_rlm` (
  `rlm_ID`      int(10) unsigned NOT NULL AUTO_INCREMENT,
  `rlm_Bucket`  varchar(64)      NOT NULL,
  `rlm_KeyHash` char(64)         NOT NULL,
  `rlm_Hits`    int(10) unsigned NOT NULL DEFAULT 0,
  `rlm_ResetAt` int(10) unsigned NOT NULL,
  PRIMARY KEY (`rlm_ID`),
  UNIQUE KEY `rlm_bucket_key_uidx` (`rlm_Bucket`, `rlm_KeyHash`),
  KEY `rlm_reset_at_idx` (`rlm_ResetAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `locations` (
  `location_id` INT NOT NULL AUTO_INCREMENT,
  `location_typeId` INT NOT NULL,
  `location_name` VARCHAR(256) NOT NULL,
  `location_address` VARCHAR(255) NOT NULL,
  `location_city` VARCHAR(255) NOT NULL,
  `location_state` VARCHAR(45) NOT NULL,
  `location_zip` VARCHAR(45) NOT NULL,
  `location_country` VARCHAR(45) NOT NULL,
  `location_phone` VARCHAR(45) NULL,
  `location_email` VARCHAR(255) NULL,
  `location_timzezone` VARCHAR(45) NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `show_address` TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`location_id`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

--
-- Table structure for table `menu_links`
--

CREATE TABLE `menu_links` (
  `linkId` mediumint(8) unsigned NOT NULL AUTO_INCREMENT,
  `linkName` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `linkUri` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `linkOrder` INT NOT NULL,
  PRIMARY KEY (`linkId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Table structure for table `pledge_denominations_pdem`
--

CREATE TABLE `pledge_denominations_pdem` (
  `pdem_id`                   mediumint(9) unsigned NOT NULL AUTO_INCREMENT,
  `pdem_plg_GroupKey`         varchar(64)           NOT NULL,
  `plg_depID`                 mediumint(9) unsigned DEFAULT NULL,
  `pdem_denominationID`       mediumint(9) unsigned NOT NULL DEFAULT '0',
  `pdem_denominationQuantity` int(11)               DEFAULT NULL,
  PRIMARY KEY (`pdem_id`),
  KEY `pdem_groupkey_idx`           (`pdem_plg_GroupKey`),
  KEY `pdem_deposit_denom_idx`      (`plg_depID`, `pdem_denominationID`),
  UNIQUE KEY `pdem_groupkey_denom_uidx` (`pdem_plg_GroupKey`, `pdem_denominationID`),
  CONSTRAINT `fk_pdem_deposit` FOREIGN KEY (`plg_depID`) REFERENCES `deposit_dep` (`dep_ID`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Volunteer Management v2 (#9705) - mirrors the volunteer section of src/mysql/upgrade/7.8.0.sql
-- Ordered so that every foreign-key target already exists.
--

--
-- Table structure for table `volunteer_ministry_vmin`
--

CREATE TABLE `volunteer_ministry_vmin` (
  `vmin_ID`               int(11)               NOT NULL AUTO_INCREMENT,
  `vmin_Name`             varchar(100)          NOT NULL,
  `vmin_Description`      varchar(255)                   DEFAULT NULL,
  `vmin_Active`           tinyint(1) unsigned   NOT NULL DEFAULT 1,
  `vmin_CreatedDate`      datetime              NOT NULL,
  `vmin_CreatedBy_per_ID` mediumint(9) unsigned          DEFAULT NULL,
  `vmin_HelpWanted`       tinyint(1)            NOT NULL DEFAULT 0,
  `vmin_HelpWantedText`   text                           DEFAULT NULL,
  `vmin_SundaySchool`     tinyint(1) unsigned   NOT NULL DEFAULT 0,
  PRIMARY KEY (`vmin_ID`),
  UNIQUE KEY `vmin_name_uidx`  (`vmin_Name`),
  KEY `vmin_active_idx`        (`vmin_Active`),
  KEY `vmin_created_by_idx`    (`vmin_CreatedBy_per_ID`),
  CONSTRAINT `fk_vmin_created_by` FOREIGN KEY (`vmin_CreatedBy_per_ID`)
      REFERENCES `person_per` (`per_ID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Table structure for table `volunteer_team_vtem`
--

CREATE TABLE `volunteer_team_vtem` (
  `vtem_ID`          int(11)             NOT NULL AUTO_INCREMENT,
  `vtem_vmin_ID`     int(11)             NOT NULL,
  `vtem_Name`        varchar(100)        NOT NULL,
  `vtem_Description` varchar(255)                 DEFAULT NULL,
  `vtem_Active`      tinyint(1) unsigned NOT NULL DEFAULT 1,
  -- D23: the Sunday School class this team staffs; qualifications write its Teacher role.
  `vtem_grp_ID`      mediumint(8) unsigned          DEFAULT NULL,
  PRIMARY KEY (`vtem_ID`),
  UNIQUE KEY `vtem_ministry_name_uidx` (`vtem_vmin_ID`, `vtem_Name`),
  UNIQUE KEY `vtem_class_group_uidx`   (`vtem_grp_ID`),
  KEY `vtem_ministry_idx`              (`vtem_vmin_ID`),
  CONSTRAINT `fk_vtem_ministry` FOREIGN KEY (`vtem_vmin_ID`)
      REFERENCES `volunteer_ministry_vmin` (`vmin_ID`) ON DELETE CASCADE,
  CONSTRAINT `fk_vtem_class_group` FOREIGN KEY (`vtem_grp_ID`)
      REFERENCES `group_grp` (`grp_ID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Table structure for table `volunteer_position_vpos`
--

CREATE TABLE `volunteer_position_vpos` (
  `vpos_ID`          int(11)             NOT NULL AUTO_INCREMENT,
  `vpos_vmin_ID`     int(11)             NOT NULL,
  `vpos_vtem_ID`     int(11)             NOT NULL,
  `vpos_Name`        varchar(100)        NOT NULL,
  `vpos_Description` varchar(255)                 DEFAULT NULL,
  `vpos_Active`      tinyint(1) unsigned NOT NULL DEFAULT 1,
  `vpos_Recruiting`  tinyint(1)          NOT NULL DEFAULT 0,
  `vpos_SelfAssignable` tinyint(1)        NOT NULL DEFAULT 1,
  `vpos_Order`       int(11)             NOT NULL DEFAULT 0,
  PRIMARY KEY (`vpos_ID`),
  UNIQUE KEY `vpos_ministry_team_name_uidx` (`vpos_vmin_ID`, `vpos_vtem_ID`, `vpos_Name`),
  KEY `vpos_ministry_active_idx`            (`vpos_vmin_ID`, `vpos_Active`),
  KEY `vpos_team_idx`                       (`vpos_vtem_ID`),
  CONSTRAINT `fk_vpos_ministry` FOREIGN KEY (`vpos_vmin_ID`)
      REFERENCES `volunteer_ministry_vmin` (`vmin_ID`) ON DELETE CASCADE,
  CONSTRAINT `fk_vpos_team` FOREIGN KEY (`vpos_vtem_ID`)
      REFERENCES `volunteer_team_vtem` (`vtem_ID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Table structure for table `volunteer_qualification_vqal`
--

CREATE TABLE `volunteer_qualification_vqal` (
  `vqal_ID`               int(11)               NOT NULL AUTO_INCREMENT,
  `vqal_per_ID`           mediumint(9) unsigned NOT NULL,
  `vqal_vpos_ID`          int(11)               NOT NULL,
  `vqal_Active`           tinyint(1) unsigned   NOT NULL DEFAULT 1,
  `vqal_GrantedDate`      datetime              NOT NULL,
  `vqal_GrantedBy_per_ID` mediumint(9) unsigned          DEFAULT NULL,
  `vqal_Notes`            varchar(255)                   DEFAULT NULL,
  PRIMARY KEY (`vqal_ID`),
  UNIQUE KEY `vqal_person_position_uidx` (`vqal_per_ID`, `vqal_vpos_ID`),
  KEY `vqal_position_active_idx`         (`vqal_vpos_ID`, `vqal_Active`),
  KEY `vqal_person_idx`                  (`vqal_per_ID`),
  KEY `vqal_granted_by_idx`              (`vqal_GrantedBy_per_ID`),
  CONSTRAINT `fk_vqal_person` FOREIGN KEY (`vqal_per_ID`)
      REFERENCES `person_per` (`per_ID`) ON DELETE CASCADE,
  CONSTRAINT `fk_vqal_position` FOREIGN KEY (`vqal_vpos_ID`)
      REFERENCES `volunteer_position_vpos` (`vpos_ID`) ON DELETE CASCADE,
  CONSTRAINT `fk_vqal_granted_by` FOREIGN KEY (`vqal_GrantedBy_per_ID`)
      REFERENCES `person_per` (`per_ID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Table structure for table `volunteer_schedule_vsch`
--

CREATE TABLE `volunteer_schedule_vsch` (
  `vsch_ID`                int(11)                                        NOT NULL AUTO_INCREMENT,
  `vsch_vmin_ID`           int(11)                                        NOT NULL,
  `vsch_vtem_ID`           int(11)                                        NOT NULL,
  `vsch_Name`              varchar(100)                                   NOT NULL,
  `vsch_LinkMode`          enum('event_type','class','ministry','event')  NOT NULL,
  `vsch_event_type_id`     int(11)                                                 DEFAULT NULL,
  `vsch_TitleFilter`       varchar(255)                                            DEFAULT NULL,
  `vsch_grp_ID`            mediumint(8) unsigned                                   DEFAULT NULL,
  `vsch_event_id`          int(11)                                                 DEFAULT NULL,
  `vsch_StartOffsetMinutes` int(11)                                       NOT NULL DEFAULT 0,
  `vsch_EndOffsetMinutes`  int(11)                                        NOT NULL DEFAULT 0,
  `vsch_WindowStart`       date                                           NOT NULL,
  `vsch_WindowEnd`         date                                                    DEFAULT NULL,
  `vsch_Active`            tinyint(1) unsigned                            NOT NULL DEFAULT 1,
  `vsch_OneOff`            tinyint(1) unsigned                            NOT NULL DEFAULT 0,
  PRIMARY KEY (`vsch_ID`),
  KEY `vsch_ministry_idx`      (`vsch_vmin_ID`),
  KEY `vsch_team_idx`          (`vsch_vtem_ID`),
  KEY `vsch_type_idx`          (`vsch_event_type_id`),
  KEY `vsch_group_idx`         (`vsch_grp_ID`),
  KEY `vsch_event_idx`         (`vsch_event_id`),
  KEY `vsch_active_window_idx` (`vsch_Active`, `vsch_WindowStart`),
  CONSTRAINT `fk_vsch_ministry` FOREIGN KEY (`vsch_vmin_ID`)
      REFERENCES `volunteer_ministry_vmin` (`vmin_ID`) ON DELETE CASCADE,
  CONSTRAINT `fk_vsch_team` FOREIGN KEY (`vsch_vtem_ID`)
      REFERENCES `volunteer_team_vtem` (`vtem_ID`) ON DELETE CASCADE,
  CONSTRAINT `fk_vsch_event_type` FOREIGN KEY (`vsch_event_type_id`)
      REFERENCES `event_types` (`type_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_vsch_group` FOREIGN KEY (`vsch_grp_ID`)
      REFERENCES `group_grp` (`grp_ID`) ON DELETE SET NULL,
  CONSTRAINT `fk_vsch_event` FOREIGN KEY (`vsch_event_id`)
      REFERENCES `events_event` (`event_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Table structure for table `volunteer_occurrence_vocc`
--

CREATE TABLE `volunteer_occurrence_vocc` (
  `vocc_ID`             int(11)                          NOT NULL AUTO_INCREMENT,
  `vocc_vsch_ID`        int(11)                          NOT NULL,
  `vocc_event_id`       int(11)                                   DEFAULT NULL,
  `vocc_OccurrenceDate` date                             NOT NULL,
  `vocc_Status`         enum('scheduled','cancelled')    NOT NULL DEFAULT 'scheduled',
  `vocc_Notes`          varchar(255)                              DEFAULT NULL,
  `vocc_GeneratedDate`  datetime                         NOT NULL,
  PRIMARY KEY (`vocc_ID`),
  UNIQUE KEY `vocc_schedule_event_uidx` (`vocc_vsch_ID`, `vocc_event_id`),
  KEY `vocc_date_idx`  (`vocc_OccurrenceDate`),
  KEY `vocc_event_idx` (`vocc_event_id`),
  CONSTRAINT `fk_vocc_schedule` FOREIGN KEY (`vocc_vsch_ID`)
      REFERENCES `volunteer_schedule_vsch` (`vsch_ID`) ON DELETE CASCADE,
  -- Nullable only so a deleted event leaves the service history behind (D20),
  -- VolunteerScheduleService sets it on every insert.
  CONSTRAINT `fk_vocc_event` FOREIGN KEY (`vocc_event_id`)
      REFERENCES `events_event` (`event_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Table structure for table `volunteer_requirement_vreq`
--

CREATE TABLE `volunteer_requirement_vreq` (
  `vreq_ID`       int(11)      NOT NULL AUTO_INCREMENT,
  `vreq_vsch_ID`  int(11)               DEFAULT NULL,
  `vreq_vocc_ID`  int(11)               DEFAULT NULL,
  `vreq_vpos_ID`  int(11)      NOT NULL,
  `vreq_MinCount` int(11)      NOT NULL DEFAULT 1,
  `vreq_MaxCount` int(11)               DEFAULT NULL,
  `vreq_Notes`    varchar(255)          DEFAULT NULL,
  PRIMARY KEY (`vreq_ID`),
  UNIQUE KEY `vreq_schedule_position_uidx`   (`vreq_vsch_ID`, `vreq_vpos_ID`),
  UNIQUE KEY `vreq_occurrence_position_uidx` (`vreq_vocc_ID`, `vreq_vpos_ID`),
  KEY `vreq_position_idx`                    (`vreq_vpos_ID`),
  CONSTRAINT `fk_vreq_schedule` FOREIGN KEY (`vreq_vsch_ID`)
      REFERENCES `volunteer_schedule_vsch` (`vsch_ID`) ON DELETE CASCADE,
  CONSTRAINT `fk_vreq_occurrence` FOREIGN KEY (`vreq_vocc_ID`)
      REFERENCES `volunteer_occurrence_vocc` (`vocc_ID`) ON DELETE CASCADE,
  CONSTRAINT `fk_vreq_position` FOREIGN KEY (`vreq_vpos_ID`)
      REFERENCES `volunteer_position_vpos` (`vpos_ID`) ON DELETE CASCADE,
  -- Exactly one parent: a template requirement belongs to a schedule, an
  -- override to an occurrence, never both and never neither. Enforced on
  -- MariaDB 10.2.1+ / MySQL 8.0.16+; parsed and ignored by MySQL 5.7.
  CONSTRAINT `vreq_one_parent_chk`
      CHECK ((`vreq_vsch_ID` IS NULL) <> (`vreq_vocc_ID` IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Table structure for table `volunteer_requirement_default_vrdf`
--

CREATE TABLE `volunteer_requirement_default_vrdf` (
  `vrdf_ID`           int(11)               NOT NULL AUTO_INCREMENT,
  `vrdf_vreq_ID`      int(11)               NOT NULL,
  `vrdf_per_ID`       mediumint(9) unsigned NOT NULL,
  `vrdf_Accepted`     tinyint(1) unsigned   NOT NULL DEFAULT 0,
  `vrdf_SetBy_per_ID` mediumint(9) unsigned          DEFAULT NULL,
  `vrdf_Sort`         smallint(6)           NOT NULL DEFAULT 0,
  PRIMARY KEY (`vrdf_ID`),
  UNIQUE KEY `vrdf_requirement_person_uidx` (`vrdf_vreq_ID`, `vrdf_per_ID`),
  KEY `vrdf_person_idx`                     (`vrdf_per_ID`),
  KEY `vrdf_set_by_idx`                     (`vrdf_SetBy_per_ID`),
  CONSTRAINT `fk_vrdf_requirement` FOREIGN KEY (`vrdf_vreq_ID`)
      REFERENCES `volunteer_requirement_vreq` (`vreq_ID`) ON DELETE CASCADE,
  CONSTRAINT `fk_vrdf_person` FOREIGN KEY (`vrdf_per_ID`)
      REFERENCES `person_per` (`per_ID`) ON DELETE CASCADE,
  CONSTRAINT `fk_vrdf_set_by` FOREIGN KEY (`vrdf_SetBy_per_ID`)
      REFERENCES `person_per` (`per_ID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Table structure for table `volunteer_assignment_vasg`
--

CREATE TABLE `volunteer_assignment_vasg` (
  `vasg_ID`                int(11)               NOT NULL AUTO_INCREMENT,
  `vasg_vocc_ID`           int(11)               NOT NULL,
  `vasg_vpos_ID`           int(11)               NOT NULL,
  `vasg_per_ID`            mediumint(9) unsigned NOT NULL,
  `vasg_vreq_ID`           int(11)                        DEFAULT NULL,
  `vasg_Status`            enum('pending','accepted','declined','cancelled','substituted','completed')
                                                 NOT NULL DEFAULT 'pending',
  `vasg_Source`            enum('coordinator','self_signup','substitute')
                                                 NOT NULL DEFAULT 'coordinator',
  `vasg_AssignedDate`      datetime              NOT NULL,
  `vasg_AssignedBy_per_ID` mediumint(9) unsigned          DEFAULT NULL,
  `vasg_RespondedDate`     datetime                       DEFAULT NULL,
  `vasg_Replaces_vasg_ID`  int(11)                        DEFAULT NULL,
  `vasg_Notes`             varchar(255)                   DEFAULT NULL,
  PRIMARY KEY (`vasg_ID`),
  UNIQUE KEY `vasg_occ_pos_per_uidx` (`vasg_vocc_ID`, `vasg_vpos_ID`, `vasg_per_ID`),
  KEY `vasg_occurrence_idx`     (`vasg_vocc_ID`, `vasg_Status`),
  KEY `vasg_person_status_idx`  (`vasg_per_ID`, `vasg_Status`),
  KEY `vasg_position_idx`       (`vasg_vpos_ID`),
  KEY `vasg_requirement_idx`    (`vasg_vreq_ID`),
  KEY `vasg_assigned_by_idx`    (`vasg_AssignedBy_per_ID`),
  KEY `vasg_replaces_idx`       (`vasg_Replaces_vasg_ID`),
  CONSTRAINT `fk_vasg_occurrence` FOREIGN KEY (`vasg_vocc_ID`)
      REFERENCES `volunteer_occurrence_vocc` (`vocc_ID`) ON DELETE CASCADE,
  CONSTRAINT `fk_vasg_position` FOREIGN KEY (`vasg_vpos_ID`)
      REFERENCES `volunteer_position_vpos` (`vpos_ID`) ON DELETE RESTRICT,
  CONSTRAINT `fk_vasg_person` FOREIGN KEY (`vasg_per_ID`)
      REFERENCES `person_per` (`per_ID`) ON DELETE CASCADE,
  CONSTRAINT `fk_vasg_requirement` FOREIGN KEY (`vasg_vreq_ID`)
      REFERENCES `volunteer_requirement_vreq` (`vreq_ID`) ON DELETE SET NULL,
  CONSTRAINT `fk_vasg_assigned_by` FOREIGN KEY (`vasg_AssignedBy_per_ID`)
      REFERENCES `person_per` (`per_ID`) ON DELETE SET NULL,
  CONSTRAINT `fk_vasg_replaces` FOREIGN KEY (`vasg_Replaces_vasg_ID`)
      REFERENCES `volunteer_assignment_vasg` (`vasg_ID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Table structure for table `volunteer_response_vrsp`
--

CREATE TABLE `volunteer_response_vrsp` (
  `vrsp_ID`           int(11)               NOT NULL AUTO_INCREMENT,
  `vrsp_vasg_ID`      int(11)               NOT NULL,
  `vrsp_per_ID`       mediumint(9) unsigned NOT NULL,
  `vrsp_Response`     enum('accepted','declined','cancelled','substitute_proposed','substitute_approved','substitute_rejected','substitute_withdrawn')
                                            NOT NULL,
  `vrsp_ResponseDate` datetime              NOT NULL,
  `vrsp_Channel`      enum('web','coordinator') NOT NULL DEFAULT 'web',
  `vrsp_Comment`      varchar(255)                   DEFAULT NULL,
  PRIMARY KEY (`vrsp_ID`),
  KEY `vrsp_assignment_idx` (`vrsp_vasg_ID`, `vrsp_ResponseDate`),
  KEY `vrsp_person_idx`     (`vrsp_per_ID`),
  CONSTRAINT `fk_vrsp_assignment` FOREIGN KEY (`vrsp_vasg_ID`)
      REFERENCES `volunteer_assignment_vasg` (`vasg_ID`) ON DELETE CASCADE,
  CONSTRAINT `fk_vrsp_person` FOREIGN KEY (`vrsp_per_ID`)
      REFERENCES `person_per` (`per_ID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Table structure for table `volunteer_swap_vswp`
--

CREATE TABLE `volunteer_swap_vswp` (
  `vswp_ID`               int(11)               NOT NULL AUTO_INCREMENT,
  `vswp_vasg_ID`          int(11)               NOT NULL,
  `vswp_ProposedBy_per_ID` mediumint(9) unsigned NOT NULL,
  `vswp_Proposed_per_ID`  mediumint(9) unsigned NOT NULL,
  `vswp_Status`           enum('proposed','approved','rejected','withdrawn') NOT NULL DEFAULT 'proposed',
  `vswp_ProposedDate`     datetime              NOT NULL,
  `vswp_DecidedDate`      datetime                       DEFAULT NULL,
  `vswp_DecidedBy_per_ID` mediumint(9) unsigned          DEFAULT NULL,
  `vswp_Comment`          varchar(255)                   DEFAULT NULL,
  PRIMARY KEY (`vswp_ID`),
  KEY `vswp_assignment_status_idx` (`vswp_vasg_ID`, `vswp_Status`),
  KEY `vswp_proposed_person_idx`   (`vswp_Proposed_per_ID`),
  KEY `vswp_proposed_by_idx`       (`vswp_ProposedBy_per_ID`),
  KEY `vswp_decided_by_idx`        (`vswp_DecidedBy_per_ID`),
  CONSTRAINT `fk_vswp_assignment` FOREIGN KEY (`vswp_vasg_ID`)
      REFERENCES `volunteer_assignment_vasg` (`vasg_ID`) ON DELETE CASCADE,
  CONSTRAINT `fk_vswp_proposed_by` FOREIGN KEY (`vswp_ProposedBy_per_ID`)
      REFERENCES `person_per` (`per_ID`) ON DELETE CASCADE,
  CONSTRAINT `fk_vswp_proposed_person` FOREIGN KEY (`vswp_Proposed_per_ID`)
      REFERENCES `person_per` (`per_ID`) ON DELETE CASCADE,
  CONSTRAINT `fk_vswp_decided_by` FOREIGN KEY (`vswp_DecidedBy_per_ID`)
      REFERENCES `person_per` (`per_ID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Table structure for table `volunteer_notification_vntf`
--

CREATE TABLE `volunteer_notification_vntf` (
  `vntf_ID`              int(11)               NOT NULL AUTO_INCREMENT,
  `vntf_Type`            enum('assignment','reminder','decline_alert','gap_alert','signup_confirm','swap_proposed','swap_resolved','help_offer','pool_add')
                                               NOT NULL,
  `vntf_Channel`         enum('email')         NOT NULL DEFAULT 'email',
  `vntf_per_ID`          mediumint(9) unsigned NOT NULL,
  `vntf_vasg_ID`         int(11)                        DEFAULT NULL,
  `vntf_vocc_ID`         int(11)                        DEFAULT NULL,
  -- D19: opaque, type-specific context for a row that hangs off NEITHER an assignment
  -- nor an occurrence. `help_offer` is the first such type — it is about a ministry and
  -- a person, and the one fact the message needs ("were they already in the pool?") is
  -- true only at the moment of the click and cannot be recomputed at delivery time.
  -- JSON, read only by the type that wrote it.
  `vntf_Context`         varchar(190)                   DEFAULT NULL,
  `vntf_DedupeKey`       varchar(190)          NOT NULL,
  `vntf_ScheduledFor`    datetime              NOT NULL,
  `vntf_Status`          enum('pending','sent','failed','skipped') NOT NULL DEFAULT 'pending',
  `vntf_Attempts`        int(11)               NOT NULL DEFAULT 0,
  `vntf_LastAttemptDate` datetime                       DEFAULT NULL,
  `vntf_SentDate`        datetime                       DEFAULT NULL,
  `vntf_LastError`       varchar(255)                   DEFAULT NULL,
  PRIMARY KEY (`vntf_ID`),
  UNIQUE KEY `vntf_dedupe_uidx` (`vntf_DedupeKey`),
  KEY `vntf_due_idx`            (`vntf_Status`, `vntf_ScheduledFor`),
  KEY `vntf_assignment_idx`     (`vntf_vasg_ID`),
  KEY `vntf_person_idx`         (`vntf_per_ID`),
  KEY `vntf_occurrence_idx`     (`vntf_vocc_ID`),
  CONSTRAINT `fk_vntf_person` FOREIGN KEY (`vntf_per_ID`)
      REFERENCES `person_per` (`per_ID`) ON DELETE CASCADE,
  CONSTRAINT `fk_vntf_assignment` FOREIGN KEY (`vntf_vasg_ID`)
      REFERENCES `volunteer_assignment_vasg` (`vasg_ID`) ON DELETE CASCADE,
  CONSTRAINT `fk_vntf_occurrence` FOREIGN KEY (`vntf_vocc_ID`)
      REFERENCES `volunteer_occurrence_vocc` (`vocc_ID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Table structure for table `volunteer_scope_vscp`
--

CREATE TABLE `volunteer_scope_vscp` (
  `vscp_ID`               int(11)                 NOT NULL AUTO_INCREMENT,
  `vscp_per_ID`           mediumint(9) unsigned   NOT NULL,
  `vscp_ScopeType`        enum('ministry','team') NOT NULL,
  `vscp_ScopeId`          int(11)                 NOT NULL,
  `vscp_GrantedDate`      datetime                NOT NULL,
  `vscp_GrantedBy_per_ID` mediumint(9) unsigned            DEFAULT NULL,
  PRIMARY KEY (`vscp_ID`),
  UNIQUE KEY `vscp_person_scope_uidx` (`vscp_per_ID`, `vscp_ScopeType`, `vscp_ScopeId`),
  KEY `vscp_person_idx`               (`vscp_per_ID`),
  KEY `vscp_scope_idx`                (`vscp_ScopeType`, `vscp_ScopeId`),
  KEY `vscp_granted_by_idx`           (`vscp_GrantedBy_per_ID`),
  CONSTRAINT `fk_vscp_person` FOREIGN KEY (`vscp_per_ID`)
      REFERENCES `person_per` (`per_ID`) ON DELETE CASCADE,
  CONSTRAINT `fk_vscp_granted_by` FOREIGN KEY (`vscp_GrantedBy_per_ID`)
      REFERENCES `person_per` (`per_ID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Volunteer v2 (#9713): the events_event -> volunteer_ministry_vmin ownership link.
--
-- Declared here rather than inside the events_event CREATE TABLE because that table is
-- created hundreds of lines before volunteer_ministry_vmin exists. ON DELETE SET NULL so
-- deleting a ministry never deletes church events (design §2.16).
--
ALTER TABLE `events_event`
    ADD CONSTRAINT `events_event_FK_ministry` FOREIGN KEY (`event_ministry_id`)
    REFERENCES `volunteer_ministry_vmin` (`vmin_ID`) ON DELETE SET NULL;

--
-- Volunteer v2 (D19): the group_grp -> volunteer_ministry_vmin ownership link.
--
-- Declared here rather than inside the group_grp CREATE TABLE because that table is
-- created long before volunteer_ministry_vmin exists. ON DELETE SET NULL so a cascade
-- can never remove a church group; the ministry-deletion path removes the pool group
-- explicitly instead (design D19).
--
ALTER TABLE `group_grp`
    ADD CONSTRAINT `group_grp_FK_ministry` FOREIGN KEY (`grp_ministry_id`)
    REFERENCES `volunteer_ministry_vmin` (`vmin_ID`) ON DELETE SET NULL;

--
-- Member Portal (#9866 / #9869): the calendars -> volunteer_ministry_vmin ownership link.
--
-- Declared here rather than inside the calendars CREATE TABLE because that table is created
-- long before volunteer_ministry_vmin exists. ON DELETE SET NULL so a cascade can never remove
-- a church calendar; the ministry-deletion path removes the ministry's own calendar explicitly
-- instead (design §5.3).
--
ALTER TABLE `calendars`
    ADD CONSTRAINT `calendars_ministry_fk` FOREIGN KEY (`ministry_id`)
    REFERENCES `volunteer_ministry_vmin` (`vmin_ID`) ON DELETE SET NULL;

--
-- Group memberships, group property definitions and note owners point at rows that exist.
--
-- Declared here because these tables are created before person_per and group_grp.
-- A membership or a property definition goes with its person or group. A note owner
-- is never deleted or detached by the database: the application removes the
-- automatic create and edit notes before it deletes a person or family, and refuses
-- the deletion when other notes remain.
--
ALTER TABLE `person2group2role_p2g2r`
    ADD CONSTRAINT `fk_p2g2r_person` FOREIGN KEY (`p2g2r_per_ID`)
    REFERENCES `person_per` (`per_ID`) ON DELETE CASCADE,
    ADD CONSTRAINT `fk_p2g2r_group` FOREIGN KEY (`p2g2r_grp_ID`)
    REFERENCES `group_grp` (`grp_ID`) ON DELETE CASCADE;

ALTER TABLE `groupprop_master`
    ADD CONSTRAINT `fk_groupprop_master_group` FOREIGN KEY (`grp_ID`)
    REFERENCES `group_grp` (`grp_ID`) ON DELETE CASCADE;

ALTER TABLE `note_nte`
    ADD CONSTRAINT `fk_nte_person` FOREIGN KEY (`nte_per_ID`)
    REFERENCES `person_per` (`per_ID`) ON DELETE RESTRICT,
    ADD CONSTRAINT `fk_nte_family` FOREIGN KEY (`nte_fam_ID`)
    REFERENCES `family_fam` (`fam_ID`) ON DELETE RESTRICT;

--
-- Table structure for table `volunteer_calendar_vcal`
-- Volunteer v2 (D25): church calendars opened to a ministry. int(11) to match calendars.calendar_id.
--

CREATE TABLE `volunteer_calendar_vcal` (
  `vcal_calendar_id` int(11) NOT NULL,
  `vcal_vmin_ID`     int(11) NOT NULL,
  PRIMARY KEY (`vcal_calendar_id`, `vcal_vmin_ID`),
  KEY `vcal_ministry_idx` (`vcal_vmin_ID`),
  CONSTRAINT `fk_vcal_calendar` FOREIGN KEY (`vcal_calendar_id`)
      REFERENCES `calendars` (`calendar_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_vcal_ministry` FOREIGN KEY (`vcal_vmin_ID`)
      REFERENCES `volunteer_ministry_vmin` (`vmin_ID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `import_batch` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `source_file` varchar(255) NOT NULL,
  `record_counts` text DEFAULT NULL,
  `report` text DEFAULT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `import_batch_restore` (
  `ibr_batch_id` int(10) unsigned NOT NULL,
  `ibr_person_id` mediumint(9) unsigned NOT NULL,
  `ibr_snapshot` longtext NOT NULL,
  PRIMARY KEY (`ibr_batch_id`, `ibr_person_id`),
  CONSTRAINT `fk_import_batch_restore_batch` FOREIGN KEY (`ibr_batch_id`) REFERENCES `import_batch` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `finance_import_receipt_fir` (
  `fir_id` varchar(32) NOT NULL,
  `fir_user_id` mediumint(9) unsigned NOT NULL,
  `fir_created_at` datetime NOT NULL,
  `fir_summary` mediumtext NOT NULL,
  PRIMARY KEY (`fir_id`),
  KEY `idx_fir_user_created` (`fir_user_id`, `fir_created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `report_preset_rpp` (
  `rpp_ID` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `rpp_per_ID` mediumint(9) unsigned NOT NULL,
  `rpp_report` varchar(64) NOT NULL,
  `rpp_name` varchar(100) NOT NULL,
  `rpp_options` mediumtext NOT NULL,
  PRIMARY KEY (`rpp_ID`),
  UNIQUE KEY `uq_rpp_user_report_name` (`rpp_per_ID`, `rpp_report`, `rpp_name`),
  CONSTRAINT `fk_report_preset_user` FOREIGN KEY (`rpp_per_ID`) REFERENCES `user_usr` (`usr_per_ID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `family_relationship_famrel` (
  `famrel_ID` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `famrel_fam_ID` mediumint(9) unsigned NOT NULL,
  `famrel_related_fam_ID` mediumint(9) unsigned NOT NULL,
  `famrel_type` varchar(20) NOT NULL,
  PRIMARY KEY (`famrel_ID`),
  UNIQUE KEY `famrel_pair_uidx` (`famrel_fam_ID`, `famrel_related_fam_ID`),
  KEY `famrel_related_fam_idx` (`famrel_related_fam_ID`),
  CONSTRAINT `fk_famrel_family` FOREIGN KEY (`famrel_fam_ID`) REFERENCES `family_fam` (`fam_ID`) ON DELETE CASCADE,
  CONSTRAINT `fk_famrel_related_family` FOREIGN KEY (`famrel_related_fam_ID`) REFERENCES `family_fam` (`fam_ID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `email_log_eml` (
  `eml_ID`        int(10) unsigned      NOT NULL AUTO_INCREMENT,
  `eml_per_ID`    mediumint(9) unsigned DEFAULT NULL,
  `eml_fam_ID`    mediumint(9) unsigned DEFAULT NULL,
  `eml_usr_ID`    mediumint(9) unsigned DEFAULT NULL,
  `eml_Address`   varchar(255)          NOT NULL,
  `eml_Kind`      varchar(50)           NOT NULL,
  `eml_Subject`   varchar(255)          NOT NULL DEFAULT '',
  `eml_Body`      longtext              DEFAULT NULL,
  `eml_Status`    varchar(20)           NOT NULL,
  `eml_Error`     text                  DEFAULT NULL,
  `eml_MessageID` varchar(255)          DEFAULT NULL,
  `eml_DateSent`  datetime              NOT NULL,
  `eml_Batch`       varchar(32)         DEFAULT NULL,
  `eml_Attempts`    tinyint(3) unsigned NOT NULL DEFAULT 0,
  `eml_NextAttempt` datetime            DEFAULT NULL,
  PRIMARY KEY (`eml_ID`),
  KEY `idx_eml_per_ID`   (`eml_per_ID`),
  KEY `idx_eml_fam_ID`   (`eml_fam_ID`),
  KEY `idx_eml_DateSent` (`eml_DateSent`),
  KEY `idx_eml_Status`   (`eml_Status`),
  KEY `idx_eml_Batch`    (`eml_Batch`),
  CONSTRAINT `fk_eml_person` FOREIGN KEY (`eml_per_ID`)
      REFERENCES `person_per` (`per_ID`) ON DELETE CASCADE,
  CONSTRAINT `fk_eml_family` FOREIGN KEY (`eml_fam_ID`)
      REFERENCES `family_fam` (`fam_ID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Member sign-in (#10463, design docs/member-sign-in-design.md §13): person-keyed
-- sign-in state, email sign-in requests, remembered devices, passkeys, given portal
-- grants and the sign-in audit. Mirrored in 7.8.3-member-sign-in.sql.
--

CREATE TABLE `person_signin_psi` (
  `psi_per_ID`            mediumint(9) unsigned NOT NULL,
  `psi_SessionVersion`    int(11)               NOT NULL DEFAULT 0,
  `psi_SignInDisabled`    tinyint(1) unsigned   NOT NULL DEFAULT 0,
  `psi_DisabledBy_usr_ID` mediumint(9) unsigned          DEFAULT NULL,
  `psi_DisabledAt`        datetime                       DEFAULT NULL,
  `psi_DisabledReason`    varchar(255)                   DEFAULT NULL,
  `psi_ProvenEmail`       varchar(255)                   DEFAULT NULL,
  `psi_ProvenAt`          datetime                       DEFAULT NULL,
  `psi_UnconfirmedEmail`  varchar(255)                   DEFAULT NULL,
  `psi_UnconfirmedSource` varchar(32)                    DEFAULT NULL,
  `psi_UnconfirmedAt`     datetime                       DEFAULT NULL,
  `psi_FirstSignIn`       datetime                       DEFAULT NULL,
  `psi_LastSignIn`        datetime                       DEFAULT NULL,
  `psi_LastMethod`        varchar(20)                    DEFAULT NULL,
  `psi_LastActivity`      datetime                       DEFAULT NULL,
  `psi_CalendarToken`     varchar(71)                    DEFAULT NULL,
  `psi_CalendarSelection` text                           DEFAULT NULL,
  `psi_Language`          varchar(20)                    DEFAULT NULL,
  `psi_FirstWalk`         varchar(20)                    DEFAULT NULL,
  PRIMARY KEY (`psi_per_ID`),
  UNIQUE KEY `psi_calendar_token_uidx` (`psi_CalendarToken`),
  KEY `psi_last_signin_idx`            (`psi_LastSignIn`),
  CONSTRAINT `fk_psi_person` FOREIGN KEY (`psi_per_ID`)
      REFERENCES `person_per` (`per_ID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `person_signin_request_psr` (
  `psr_ID`          int(11)               NOT NULL AUTO_INCREMENT,
  `psr_per_ID`      mediumint(9) unsigned NOT NULL,
  `psr_Email`       varchar(255)          NOT NULL,
  `psr_TokenHash`   char(64)              NOT NULL,
  `psr_CodeHash`    char(64)              NOT NULL,
  `psr_BrowserHash` char(64)              NOT NULL,
  `psr_Attempts`    int(11)               NOT NULL DEFAULT 0,
  `psr_CreatedAt`   datetime              NOT NULL,
  `psr_ExpiresAt`   datetime              NOT NULL,
  `psr_UsedAt`      datetime                       DEFAULT NULL,
  `psr_CancelledAt` datetime                       DEFAULT NULL,
  PRIMARY KEY (`psr_ID`),
  UNIQUE KEY `psr_token_uidx` (`psr_TokenHash`),
  KEY `psr_person_idx`        (`psr_per_ID`),
  KEY `psr_expires_idx`       (`psr_ExpiresAt`),
  CONSTRAINT `fk_psr_person` FOREIGN KEY (`psr_per_ID`)
      REFERENCES `person_per` (`per_ID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `person_email_change_pec` (
  `pec_ID`          int(11)                  NOT NULL AUTO_INCREMENT,
  `pec_per_ID`      mediumint(9) unsigned    NOT NULL,
  `pec_Kind`        enum('change','confirm') NOT NULL,
  `pec_Email`       varchar(100)             NOT NULL,
  `pec_TokenHash`   char(64)                 NOT NULL,
  `pec_CreatedAt`   datetime                 NOT NULL,
  `pec_ExpiresAt`   datetime                 NOT NULL,
  `pec_UsedAt`      datetime                          DEFAULT NULL,
  `pec_CancelledAt` datetime                          DEFAULT NULL,
  PRIMARY KEY (`pec_ID`),
  UNIQUE KEY `pec_token_uidx` (`pec_TokenHash`),
  KEY `pec_person_idx`        (`pec_per_ID`),
  CONSTRAINT `fk_pec_person` FOREIGN KEY (`pec_per_ID`)
      REFERENCES `person_per` (`per_ID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `person_device_pdv` (
  `pdv_ID`         int(11)                 NOT NULL AUTO_INCREMENT,
  `pdv_per_ID`     mediumint(9) unsigned   NOT NULL,
  `pdv_TokenHash`  char(64)                NOT NULL,
  `pdv_Kind`       enum('browser','app')   NOT NULL DEFAULT 'browser',
  `pdv_Label`      varchar(255)                     DEFAULT NULL,
  `pdv_CreatedAt`  datetime                NOT NULL,
  `pdv_LastUsedAt` datetime                         DEFAULT NULL,
  `pdv_ExpiresAt`  datetime                NOT NULL,
  `pdv_RevokedAt`  datetime                         DEFAULT NULL,
  PRIMARY KEY (`pdv_ID`),
  UNIQUE KEY `pdv_token_uidx` (`pdv_TokenHash`),
  KEY `pdv_person_idx`        (`pdv_per_ID`),
  CONSTRAINT `fk_pdv_person` FOREIGN KEY (`pdv_per_ID`)
      REFERENCES `person_per` (`per_ID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `person_device_token_pdt` (
  `pdt_TokenHash`  char(64)  NOT NULL,
  `pdt_pdv_ID`     int(11)   NOT NULL,
  `pdt_ReplacedAt` datetime  NOT NULL,
  PRIMARY KEY (`pdt_TokenHash`),
  KEY `pdt_device_idx` (`pdt_pdv_ID`),
  CONSTRAINT `fk_pdt_device` FOREIGN KEY (`pdt_pdv_ID`)
      REFERENCES `person_device_pdv` (`pdv_ID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `person_passkey_ppk` (
  `ppk_ID`             int(11)               NOT NULL AUTO_INCREMENT,
  `ppk_per_ID`         mediumint(9) unsigned NOT NULL,
  `ppk_CredentialId`   text                  NOT NULL,
  `ppk_CredentialHash` char(64)              NOT NULL,
  `ppk_PublicKey`      text                  NOT NULL,
  `ppk_SignCount`      bigint(20)            NOT NULL DEFAULT 0,
  `ppk_UserHandle`     varchar(128)                   DEFAULT NULL,
  `ppk_Transports`     varchar(255)                   DEFAULT NULL,
  `ppk_Label`          varchar(255)                   DEFAULT NULL,
  `ppk_CreatedAt`      datetime              NOT NULL,
  `ppk_LastUsedAt`     datetime                       DEFAULT NULL,
  PRIMARY KEY (`ppk_ID`),
  UNIQUE KEY `ppk_credential_uidx` (`ppk_CredentialHash`),
  KEY `ppk_person_idx`             (`ppk_per_ID`),
  CONSTRAINT `fk_ppk_person` FOREIGN KEY (`ppk_per_ID`)
      REFERENCES `person_per` (`per_ID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `portal_grant_pgr` (
  `pgr_ID`               int(11)               NOT NULL AUTO_INCREMENT,
  `pgr_per_ID`           mediumint(9) unsigned NOT NULL,
  `pgr_Capability`       varchar(128)          NOT NULL,
  `pgr_ScopeType`        varchar(32)           NOT NULL DEFAULT 'none',
  `pgr_ScopeId`          int(11)               NOT NULL DEFAULT 0,
  `pgr_EndsAt`           datetime                       DEFAULT NULL,
  `pgr_Reason`           varchar(255)                   DEFAULT NULL,
  `pgr_GrantedBy_usr_ID` mediumint(9) unsigned          DEFAULT NULL,
  `pgr_GrantedAt`        datetime              NOT NULL,
  PRIMARY KEY (`pgr_ID`),
  UNIQUE KEY `pgr_person_capability_scope_uidx` (`pgr_per_ID`, `pgr_Capability`, `pgr_ScopeType`, `pgr_ScopeId`),
  KEY `pgr_capability_idx`                      (`pgr_Capability`),
  CONSTRAINT `fk_pgr_person` FOREIGN KEY (`pgr_per_ID`)
      REFERENCES `person_per` (`per_ID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `portal_signin_audit_psa` (
  `psa_ID`           int(11)               NOT NULL AUTO_INCREMENT,
  `psa_Time`         datetime              NOT NULL,
  `psa_per_ID`       mediumint(9) unsigned          DEFAULT NULL,
  `psa_Event`        varchar(32)           NOT NULL,
  `psa_Method`       varchar(20)                    DEFAULT NULL,
  `psa_Reason`       varchar(64)                    DEFAULT NULL,
  `psa_Actor_usr_ID` mediumint(9) unsigned          DEFAULT NULL,
  `psa_Email`        varchar(255)                   DEFAULT NULL,
  `psa_IP`           varchar(45)                    DEFAULT NULL,
  `psa_Detail`       varchar(255)                   DEFAULT NULL,
  PRIMARY KEY (`psa_ID`),
  KEY `psa_person_time_idx` (`psa_per_ID`, `psa_Time`),
  KEY `psa_time_idx`        (`psa_Time`),
  KEY `psa_email_time_idx`  (`psa_Email`(190), `psa_Time`),
  KEY `psa_ip_time_idx`     (`psa_IP`, `psa_Time`),
  CONSTRAINT `fk_psa_person` FOREIGN KEY (`psa_per_ID`)
      REFERENCES `person_per` (`per_ID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `login_as_person_session_lps` (
  `lps_ID`           int(11)               NOT NULL AUTO_INCREMENT,
  `lps_Actor_usr_ID` mediumint(9) unsigned NOT NULL,
  `lps_per_ID`       mediumint(9) unsigned NOT NULL,
  `lps_Started`      datetime              NOT NULL,
  `lps_Ended`        datetime                       DEFAULT NULL,
  `lps_EndReason`    varchar(16)                    DEFAULT NULL,
  PRIMARY KEY (`lps_ID`),
  KEY `lps_person_started_idx` (`lps_per_ID`, `lps_Started`),
  KEY `lps_actor_started_idx`  (`lps_Actor_usr_ID`, `lps_Started`),
  CONSTRAINT `fk_lps_person` FOREIGN KEY (`lps_per_ID`)
      REFERENCES `person_per` (`per_ID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `login_as_person_action_lpa` (
  `lpa_ID`     int(11)              NOT NULL AUTO_INCREMENT,
  `lpa_lps_ID` int(11)              NOT NULL,
  `lpa_Time`   datetime             NOT NULL,
  `lpa_Method` varchar(10)          NOT NULL,
  `lpa_Path`   varchar(255)         NOT NULL,
  `lpa_Status` smallint(5) unsigned          DEFAULT NULL,
  PRIMARY KEY (`lpa_ID`),
  KEY `lpa_session_time_idx` (`lpa_lps_ID`, `lpa_Time`),
  CONSTRAINT `fk_lpa_session` FOREIGN KEY (`lpa_lps_ID`)
      REFERENCES `login_as_person_session_lps` (`lps_ID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `role_rol` (
  `rol_ID`         int(11)      NOT NULL AUTO_INCREMENT,
  `rol_Key`        varchar(64)  NOT NULL,
  `rol_Name`       varchar(128) NOT NULL,
  `rol_Kind`       varchar(16)  NOT NULL,
  `rol_Version`    int(11)      NOT NULL DEFAULT 1,
  `rol_CopiedFrom` varchar(64)           DEFAULT NULL,
  `rol_Disabled`   tinyint(1) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`rol_ID`),
  UNIQUE KEY `rol_key_uidx` (`rol_Key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `role_grant_rgr` (
  `rgr_ID`         int(11)     NOT NULL AUTO_INCREMENT,
  `rgr_rol_ID`     int(11)     NOT NULL,
  `rgr_Permission` varchar(64) NOT NULL,
  `rgr_Scope`      varchar(32) NOT NULL DEFAULT 'all',
  PRIMARY KEY (`rgr_ID`),
  UNIQUE KEY `rgr_role_permission_scope_uidx` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`),
  CONSTRAINT `fk_rgr_role` FOREIGN KEY (`rgr_rol_ID`)
      REFERENCES `role_rol` (`rol_ID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `user_role_uro` (
  `uro_usr_ID`             mediumint(9) unsigned NOT NULL,
  `uro_rol_ID`             int(11)               NOT NULL,
  `uro_AssignedBy_usr_ID`  mediumint(9) unsigned          DEFAULT NULL,
  `uro_ApprovedBy_usr_ID`  mediumint(9) unsigned          DEFAULT NULL,
  `uro_AssignedAt`         datetime              NOT NULL,
  PRIMARY KEY (`uro_usr_ID`, `uro_rol_ID`),
  KEY `uro_rol_idx` (`uro_rol_ID`),
  CONSTRAINT `fk_uro_user` FOREIGN KEY (`uro_usr_ID`)
      REFERENCES `user_usr` (`usr_per_ID`) ON DELETE CASCADE,
  CONSTRAINT `fk_uro_role` FOREIGN KEY (`uro_rol_ID`)
      REFERENCES `role_rol` (`rol_ID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `role_audit_rau` (
  `rau_ID`             int(11)               NOT NULL AUTO_INCREMENT,
  `rau_Actor_usr_ID`   mediumint(9) unsigned          DEFAULT NULL,
  `rau_Subject_usr_ID` mediumint(9) unsigned          DEFAULT NULL,
  `rau_Action`         varchar(32)           NOT NULL,
  `rau_Detail`         text                           DEFAULT NULL,
  `rau_Time`           datetime              NOT NULL,
  PRIMARY KEY (`rau_ID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `address_suggestion_asg` (
  `asg_ID`                int(10) unsigned      NOT NULL AUTO_INCREMENT,
  `asg_fam_ID`            mediumint(9) unsigned DEFAULT NULL,
  `asg_per_ID`            mediumint(9) unsigned DEFAULT NULL,
  `asg_Provider`          varchar(50)           NOT NULL DEFAULT '',
  `asg_Address1`          varchar(255)          DEFAULT NULL,
  `asg_City`              varchar(50)           DEFAULT NULL,
  `asg_State`             varchar(50)           DEFAULT NULL,
  `asg_Zip`               varchar(50)           DEFAULT NULL,
  `asg_Country`           varchar(50)           DEFAULT NULL,
  `asg_Status`            varchar(20)           NOT NULL DEFAULT 'pending',
  `asg_AddressHash`       char(40)              NOT NULL DEFAULT '',
  `asg_DateCreated`       datetime              NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `asg_DateResolved`      datetime              DEFAULT NULL,
  `asg_ResolvedBy_per_ID` mediumint(9) unsigned DEFAULT NULL,
  PRIMARY KEY (`asg_ID`),
  KEY `idx_asg_fam_ID` (`asg_fam_ID`),
  KEY `idx_asg_per_ID` (`asg_per_ID`),
  KEY `idx_asg_Status` (`asg_Status`),
  CONSTRAINT `fk_asg_family` FOREIGN KEY (`asg_fam_ID`)
      REFERENCES `family_fam` (`fam_ID`) ON DELETE CASCADE,
  CONSTRAINT `fk_asg_person` FOREIGN KEY (`asg_per_ID`)
      REFERENCES `person_per` (`per_ID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `important_date_type_idt` (
  `idt_ID`             int(11)              NOT NULL AUTO_INCREMENT,
  `idt_Key`            varchar(50)          NOT NULL,
  `idt_Name`           varchar(100)         NOT NULL,
  `idt_AppliesTo`      varchar(10)          NOT NULL,
  `idt_AllowMultiple`  tinyint(1) unsigned  NOT NULL DEFAULT 0,
  `idt_ShowOnCalendar` tinyint(1) unsigned  NOT NULL DEFAULT 1,
  `idt_Active`         tinyint(1) unsigned  NOT NULL DEFAULT 1,
  `idt_Order`          smallint(5)          NOT NULL DEFAULT 0,
  PRIMARY KEY (`idt_ID`),
  UNIQUE KEY `idt_key_uidx` (`idt_Key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `important_date_type_idt` (`idt_ID`, `idt_Key`, `idt_Name`, `idt_AppliesTo`, `idt_AllowMultiple`, `idt_ShowOnCalendar`, `idt_Active`, `idt_Order`) VALUES
  (1, 'baptism', 'Baptism', 'person', 0, 1, 1, 0),
  (2, 'dedication', 'Dedication', 'person', 0, 1, 1, 1),
  (3, 'confirmation', 'Confirmation', 'person', 0, 1, 1, 2),
  (4, 'first-communion', 'First Communion', 'person', 0, 1, 0, 3),
  (5, 'spiritual-birthday', 'Spiritual Birthday', 'person', 0, 1, 0, 4),
  (6, 'ordination', 'Ordination', 'person', 0, 1, 0, 5),
  (7, 'house-blessing', 'House Blessing', 'family', 0, 1, 0, 6);

CREATE TABLE `person_important_date_pid` (
  `pid_ID`             int(11)               NOT NULL AUTO_INCREMENT,
  `pid_per_ID`         mediumint(9) unsigned NOT NULL,
  `pid_idt_ID`         int(11)               NOT NULL,
  `pid_Month`          tinyint(3) unsigned   NOT NULL,
  `pid_Day`            tinyint(3) unsigned   NOT NULL,
  `pid_Year`           smallint(5) unsigned           DEFAULT NULL,
  `pid_Note`           varchar(255)                   DEFAULT NULL,
  `pid_DateEntered`    datetime              NOT NULL,
  `pid_EnteredBy`      mediumint(9) unsigned          DEFAULT NULL,
  `pid_DateLastEdited` datetime                       DEFAULT NULL,
  `pid_EditedBy`       mediumint(9) unsigned          DEFAULT NULL,
  PRIMARY KEY (`pid_ID`),
  KEY `pid_owner_type_idx` (`pid_per_ID`, `pid_idt_ID`),
  KEY `pid_type_month_day_idx` (`pid_idt_ID`, `pid_Month`, `pid_Day`),
  CONSTRAINT `fk_pid_person` FOREIGN KEY (`pid_per_ID`)
      REFERENCES `person_per` (`per_ID`) ON DELETE CASCADE,
  CONSTRAINT `fk_pid_type` FOREIGN KEY (`pid_idt_ID`)
      REFERENCES `important_date_type_idt` (`idt_ID`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `family_important_date_fid` (
  `fid_ID`             int(11)               NOT NULL AUTO_INCREMENT,
  `fid_fam_ID`         mediumint(9) unsigned NOT NULL,
  `fid_idt_ID`         int(11)               NOT NULL,
  `fid_Month`          tinyint(3) unsigned   NOT NULL,
  `fid_Day`            tinyint(3) unsigned   NOT NULL,
  `fid_Year`           smallint(5) unsigned           DEFAULT NULL,
  `fid_Note`           varchar(255)                   DEFAULT NULL,
  `fid_DateEntered`    datetime              NOT NULL,
  `fid_EnteredBy`      mediumint(9) unsigned          DEFAULT NULL,
  `fid_DateLastEdited` datetime                       DEFAULT NULL,
  `fid_EditedBy`       mediumint(9) unsigned          DEFAULT NULL,
  PRIMARY KEY (`fid_ID`),
  KEY `fid_owner_type_idx` (`fid_fam_ID`, `fid_idt_ID`),
  KEY `fid_type_month_day_idx` (`fid_idt_ID`, `fid_Month`, `fid_Day`),
  CONSTRAINT `fk_fid_family` FOREIGN KEY (`fid_fam_ID`)
      REFERENCES `family_fam` (`fam_ID`) ON DELETE CASCADE,
  CONSTRAINT `fk_fid_type` FOREIGN KEY (`fid_idt_ID`)
      REFERENCES `important_date_type_idt` (`idt_ID`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `lifecycle_type_lct` (
  `lct_ID`     int(11)              NOT NULL AUTO_INCREMENT,
  `lct_Key`    varchar(50)          NOT NULL,
  `lct_Name`   varchar(100)                  DEFAULT NULL,
  `lct_Kind`   varchar(10)          NOT NULL,
  `lct_Active` tinyint(1) unsigned  NOT NULL DEFAULT 1,
  `lct_Order`  smallint(5)          NOT NULL DEFAULT 0,
  PRIMARY KEY (`lct_ID`),
  UNIQUE KEY `lct_key_uidx` (`lct_Key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `lifecycle_record_lcr` (
  `lcr_ID`               int(11)               NOT NULL AUTO_INCREMENT,
  `lcr_lct_ID`           int(11)               NOT NULL,
  `lcr_per_ID`           mediumint(9) unsigned NOT NULL,
  `lcr_Date`             date                  NOT NULL,
  `lcr_partner_per_ID`   mediumint(9) unsigned          DEFAULT NULL,
  `lcr_PartnerName`      varchar(150)                   DEFAULT NULL,
  `lcr_officiant_per_ID` mediumint(9) unsigned          DEFAULT NULL,
  `lcr_OfficiantName`    varchar(150)                   DEFAULT NULL,
  `lcr_Witnesses`        varchar(500)                   DEFAULT NULL,
  `lcr_Place`            varchar(255)                   DEFAULT NULL,
  `lcr_Volume`           varchar(20)                    DEFAULT NULL,
  `lcr_Page`             varchar(20)                    DEFAULT NULL,
  `lcr_Entry`            varchar(20)                    DEFAULT NULL,
  `lcr_Remarks`          varchar(1000)                  DEFAULT NULL,
  `lcr_DateEntered`      datetime              NOT NULL,
  `lcr_EnteredBy`        mediumint(9) unsigned          DEFAULT NULL,
  `lcr_DateLastEdited`   datetime                       DEFAULT NULL,
  `lcr_EditedBy`         mediumint(9) unsigned          DEFAULT NULL,
  `lcr_CreateToken`      varchar(36)                    DEFAULT NULL,
  PRIMARY KEY (`lcr_ID`),
  UNIQUE KEY `lcr_create_token_uidx` (`lcr_CreateToken`),
  KEY `lcr_person_idx` (`lcr_per_ID`),
  KEY `lcr_partner_idx` (`lcr_partner_per_ID`),
  KEY `lcr_officiant_idx` (`lcr_officiant_per_ID`),
  KEY `lcr_type_date_idx` (`lcr_lct_ID`, `lcr_Date`),
  KEY `lcr_date_idx` (`lcr_Date`),
  CONSTRAINT `fk_lcr_type` FOREIGN KEY (`lcr_lct_ID`)
      REFERENCES `lifecycle_type_lct` (`lct_ID`) ON DELETE RESTRICT,
  CONSTRAINT `fk_lcr_person` FOREIGN KEY (`lcr_per_ID`)
      REFERENCES `person_per` (`per_ID`) ON DELETE RESTRICT,
  CONSTRAINT `fk_lcr_partner` FOREIGN KEY (`lcr_partner_per_ID`)
      REFERENCES `person_per` (`per_ID`) ON DELETE RESTRICT,
  CONSTRAINT `fk_lcr_officiant` FOREIGN KEY (`lcr_officiant_per_ID`)
      REFERENCES `person_per` (`per_ID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `lifecycle_type_lct` (`lct_Key`, `lct_Kind`, `lct_Active`, `lct_Order`) VALUES
  ('baptism', 'general', 1, 0),
  ('dedication', 'general', 1, 1),
  ('confirmation', 'general', 1, 2),
  ('marriage', 'marriage', 1, 3),
  ('ordination', 'general', 1, 4),
  ('funeral', 'funeral', 1, 5);

INSERT IGNORE INTO `role_rol` (`rol_Key`, `rol_Name`, `rol_Kind`) VALUES ('office-staff', 'Office Staff', 'builtin');
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'groups.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'office-staff' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'groups.properties.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'office-staff' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'sundayschool.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'office-staff' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'events.create', 'all' FROM `role_rol` WHERE `rol_Key` = 'office-staff' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'calendars.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'office-staff' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'places.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'office-staff' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'people.create', 'all' FROM `role_rol` WHERE `rol_Key` = 'office-staff' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'families.create', 'all' FROM `role_rol` WHERE `rol_Key` = 'office-staff' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'cart.to-family', 'all' FROM `role_rol` WHERE `rol_Key` = 'office-staff' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'people.update', 'all' FROM `role_rol` WHERE `rol_Key` = 'office-staff' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'families.update', 'all' FROM `role_rol` WHERE `rol_Key` = 'office-staff' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'people.properties.assign', 'all' FROM `role_rol` WHERE `rol_Key` = 'office-staff' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'whycame.update', 'all' FROM `role_rol` WHERE `rol_Key` = 'office-staff' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'people.verify', 'all' FROM `role_rol` WHERE `rol_Key` = 'office-staff' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'groups.member-properties.update', 'all' FROM `role_rol` WHERE `rol_Key` = 'office-staff' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'email.mailto', 'all' FROM `role_rol` WHERE `rol_Key` = 'office-staff' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'export.people', 'all' FROM `role_rol` WHERE `rol_Key` = 'office-staff' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'groups.roles.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'office-staff' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'groups.settings.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'office-staff' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'people.register.update', 'all' FROM `role_rol` WHERE `rol_Key` = 'office-staff' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'people.register.read', 'all' FROM `role_rol` WHERE `rol_Key` = 'office-staff' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_rol` (`rol_Key`, `rol_Name`, `rol_Kind`) VALUES ('pastor', 'Pastor', 'builtin');
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'groups.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'pastor' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'groups.properties.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'pastor' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'sundayschool.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'pastor' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'events.create', 'all' FROM `role_rol` WHERE `rol_Key` = 'pastor' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'calendars.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'pastor' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'places.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'pastor' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'people.create', 'all' FROM `role_rol` WHERE `rol_Key` = 'pastor' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'families.create', 'all' FROM `role_rol` WHERE `rol_Key` = 'pastor' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'cart.to-family', 'all' FROM `role_rol` WHERE `rol_Key` = 'pastor' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'people.update', 'all' FROM `role_rol` WHERE `rol_Key` = 'pastor' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'families.update', 'all' FROM `role_rol` WHERE `rol_Key` = 'pastor' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'people.properties.assign', 'all' FROM `role_rol` WHERE `rol_Key` = 'pastor' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'whycame.update', 'all' FROM `role_rol` WHERE `rol_Key` = 'pastor' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'people.verify', 'all' FROM `role_rol` WHERE `rol_Key` = 'pastor' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'groups.member-properties.update', 'all' FROM `role_rol` WHERE `rol_Key` = 'pastor' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'notes.read', 'all' FROM `role_rol` WHERE `rol_Key` = 'pastor' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'notes.create', 'all' FROM `role_rol` WHERE `rol_Key` = 'pastor' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'email.mailto', 'all' FROM `role_rol` WHERE `rol_Key` = 'pastor' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'export.people', 'all' FROM `role_rol` WHERE `rol_Key` = 'pastor' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'groups.roles.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'pastor' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'groups.settings.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'pastor' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'people.register.update', 'all' FROM `role_rol` WHERE `rol_Key` = 'pastor' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'people.register.read', 'all' FROM `role_rol` WHERE `rol_Key` = 'pastor' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_rol` (`rol_Key`, `rol_Name`, `rol_Kind`) VALUES ('finance-manager', 'Finance Manager', 'builtin');
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'finance.deposits.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'finance-manager' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'finance.pledges.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'finance-manager' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'finance.reports.read', 'all' FROM `role_rol` WHERE `rol_Key` = 'finance-manager' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'finance.settings.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'finance-manager' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'fundraisers.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'finance-manager' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_rol` (`rol_Key`, `rol_Name`, `rol_Kind`) VALUES ('notes.view', 'Notes: Read', 'builtin');
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'notes.read', 'all' FROM `role_rol` WHERE `rol_Key` = 'notes.view' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_rol` (`rol_Key`, `rol_Name`, `rol_Kind`) VALUES ('people.add', 'People: Add', 'builtin');
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'people.create', 'all' FROM `role_rol` WHERE `rol_Key` = 'people.add' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'families.create', 'all' FROM `role_rol` WHERE `rol_Key` = 'people.add' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'cart.to-family', 'all' FROM `role_rol` WHERE `rol_Key` = 'people.add' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_rol` (`rol_Key`, `rol_Name`, `rol_Kind`) VALUES ('people.edit', 'People: Edit', 'builtin');
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'people.update', 'all' FROM `role_rol` WHERE `rol_Key` = 'people.edit' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'families.update', 'all' FROM `role_rol` WHERE `rol_Key` = 'people.edit' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'people.properties.assign', 'all' FROM `role_rol` WHERE `rol_Key` = 'people.edit' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'whycame.update', 'all' FROM `role_rol` WHERE `rol_Key` = 'people.edit' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'people.verify', 'all' FROM `role_rol` WHERE `rol_Key` = 'people.edit' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'groups.member-properties.update', 'all' FROM `role_rol` WHERE `rol_Key` = 'people.edit' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'people.register.update', 'all' FROM `role_rol` WHERE `rol_Key` = 'people.edit' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'people.register.read', 'all' FROM `role_rol` WHERE `rol_Key` = 'people.edit' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_rol` (`rol_Key`, `rol_Name`, `rol_Kind`) VALUES ('people.delete', 'People: Delete', 'builtin');
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'people.delete', 'all' FROM `role_rol` WHERE `rol_Key` = 'people.delete' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'families.delete', 'all' FROM `role_rol` WHERE `rol_Key` = 'people.delete' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_rol` (`rol_Key`, `rol_Name`, `rol_Kind`) VALUES ('people.export', 'People: Export', 'builtin');
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'export.people', 'all' FROM `role_rol` WHERE `rol_Key` = 'people.export' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_rol` (`rol_Key`, `rol_Name`, `rol_Kind`) VALUES ('email.log', 'Email: Log', 'builtin');
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'communication.log.read', 'all' FROM `role_rol` WHERE `rol_Key` = 'email.log' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_rol` (`rol_Key`, `rol_Name`, `rol_Kind`) VALUES ('groups.roles', 'Groups: Member Roles', 'builtin');
INSERT IGNORE INTO `role_rol` (`rol_Key`, `rol_Name`, `rol_Kind`) VALUES ('groups.settings', 'Groups: Settings', 'builtin');
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'groups.roles.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'groups.roles' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'groups.settings.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'groups.settings' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_rol` (`rol_Key`, `rol_Name`, `rol_Kind`) VALUES ('sunday-school-teacher', 'Sunday School Coordinator', 'builtin');
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'sundayschool.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'sunday-school-teacher' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'sundayschool.events.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'sunday-school-teacher' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_rol` (`rol_Key`, `rol_Name`, `rol_Kind`) VALUES ('groups.manage', 'Groups: Manage', 'builtin');
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'groups.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'groups.manage' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'groups.properties.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'groups.manage' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'sundayschool.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'groups.manage' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_rol` (`rol_Key`, `rol_Name`, `rol_Kind`) VALUES ('finance', 'Finance', 'builtin');
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'finance.deposits.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'finance' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'finance.pledges.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'finance' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'finance.reports.read', 'all' FROM `role_rol` WHERE `rol_Key` = 'finance' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_rol` (`rol_Key`, `rol_Name`, `rol_Kind`) VALUES ('finance.settings', 'Finance: Settings', 'builtin');
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'finance.deposits.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'finance.settings' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'finance.pledges.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'finance.settings' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'finance.reports.read', 'all' FROM `role_rol` WHERE `rol_Key` = 'finance.settings' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'finance.settings.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'finance.settings' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_rol` (`rol_Key`, `rol_Name`, `rol_Kind`) VALUES ('fundraisers.manage', 'Fundraisers: Manage', 'builtin');
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'fundraisers.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'fundraisers.manage' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_rol` (`rol_Key`, `rol_Name`, `rol_Kind`) VALUES ('ministries.manage-all', 'Ministries: Manage All', 'builtin');
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'ministries.access', 'all' FROM `role_rol` WHERE `rol_Key` = 'ministries.manage-all' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'ministries.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'ministries.manage-all' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_rol` (`rol_Key`, `rol_Name`, `rol_Kind`) VALUES ('ministries.manage-mine', 'Ministries: Manage Mine', 'builtin');
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'ministries.access', 'all' FROM `role_rol` WHERE `rol_Key` = 'ministries.manage-mine' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'ministries.manage', 'my-ministries' FROM `role_rol` WHERE `rol_Key` = 'ministries.manage-mine' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'ministries.settings.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'ministries.manage-mine' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_rol` (`rol_Key`, `rol_Name`, `rol_Kind`) VALUES ('ministries.settings', 'Ministry Settings', 'builtin');
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'ministries.settings.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'ministries.settings' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_rol` (`rol_Key`, `rol_Name`, `rol_Kind`) VALUES ('notes', 'Notes', 'builtin');
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'notes.read', 'all' FROM `role_rol` WHERE `rol_Key` = 'notes' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'notes.create', 'all' FROM `role_rol` WHERE `rol_Key` = 'notes' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_rol` (`rol_Key`, `rol_Name`, `rol_Kind`) VALUES ('events.add', 'Events: Add', 'builtin');
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'events.create', 'all' FROM `role_rol` WHERE `rol_Key` = 'events.add' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'calendars.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'events.add' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_rol` (`rol_Key`, `rol_Name`, `rol_Kind`) VALUES ('email', 'Email', 'builtin');
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'email.mailto', 'all' FROM `role_rol` WHERE `rol_Key` = 'email' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_rol` (`rol_Key`, `rol_Name`, `rol_Kind`) VALUES ('places-manager', 'Manage places', 'builtin');
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'places.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'places-manager' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_rol` (`rol_Key`, `rol_Name`, `rol_Kind`) VALUES ('administrator', 'Administrator', 'builtin');
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'system.admin', 'all' FROM `role_rol` WHERE `rol_Key` = 'administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'system.backup', 'all' FROM `role_rol` WHERE `rol_Key` = 'administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'roles.assign', 'all' FROM `role_rol` WHERE `rol_Key` = 'administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'places.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'finance.settings.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'directory.read', 'all' FROM `role_rol` WHERE `rol_Key` = 'administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'people.create', 'all' FROM `role_rol` WHERE `rol_Key` = 'administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'families.create', 'all' FROM `role_rol` WHERE `rol_Key` = 'administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'cart.to-family', 'all' FROM `role_rol` WHERE `rol_Key` = 'administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'people.update', 'all' FROM `role_rol` WHERE `rol_Key` = 'administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'families.update', 'all' FROM `role_rol` WHERE `rol_Key` = 'administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'people.properties.assign', 'all' FROM `role_rol` WHERE `rol_Key` = 'administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'whycame.update', 'all' FROM `role_rol` WHERE `rol_Key` = 'administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'people.verify', 'all' FROM `role_rol` WHERE `rol_Key` = 'administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'groups.member-properties.update', 'all' FROM `role_rol` WHERE `rol_Key` = 'administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'people.delete', 'all' FROM `role_rol` WHERE `rol_Key` = 'administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'families.delete', 'all' FROM `role_rol` WHERE `rol_Key` = 'administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'groups.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'groups.properties.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'sundayschool.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'sundayschool.events.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'ministries.access', 'all' FROM `role_rol` WHERE `rol_Key` = 'administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'ministries.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'ministries.settings.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'events.read', 'all' FROM `role_rol` WHERE `rol_Key` = 'administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'events.create', 'all' FROM `role_rol` WHERE `rol_Key` = 'administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'calendars.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'email.mailto', 'all' FROM `role_rol` WHERE `rol_Key` = 'administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'export.people', 'all' FROM `role_rol` WHERE `rol_Key` = 'administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'communication.log.read', 'all' FROM `role_rol` WHERE `rol_Key` = 'administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'groups.roles.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'groups.settings.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'people.register.update', 'all' FROM `role_rol` WHERE `rol_Key` = 'administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'people.register.read', 'all' FROM `role_rol` WHERE `rol_Key` = 'administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_rol` (`rol_Key`, `rol_Name`, `rol_Kind`) VALUES ('legacy-administrator', 'Legacy Administrator', 'builtin');
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'directory.read', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'people.create', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'families.create', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'cart.to-family', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'people.update', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'families.update', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'people.properties.assign', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'whycame.update', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'people.verify', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'groups.member-properties.update', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'people.delete', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'families.delete', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'groups.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'groups.properties.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'sundayschool.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'sundayschool.events.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'finance.deposits.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'finance.pledges.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'finance.reports.read', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'finance.settings.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'fundraisers.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'ministries.access', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'ministries.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'ministries.settings.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'notes.read', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'notes.create', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'events.read', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'events.create', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'calendars.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'places.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'email.mailto', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'system.admin', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'system.backup', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'roles.assign', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'export.people', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'communication.log.read', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'groups.roles.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'groups.settings.manage', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'people.register.update', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'people.register.read', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';
INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`) SELECT `rol_ID`, 'notes.private.read', 'all' FROM `role_rol` WHERE `rol_Key` = 'legacy-administrator' AND `rol_Kind` = 'builtin';

CREATE TABLE `finance_audit_faud` (
  `faud_ID`         bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `faud_Date`       datetime            NOT NULL,
  `faud_ActorPerId` int(11)             NOT NULL,
  `faud_Action`     varchar(40)         NOT NULL,
  `faud_EntityType` varchar(20)         NOT NULL,
  `faud_EntityId`   varchar(64)         NOT NULL,
  `faud_Before`     longtext            DEFAULT NULL,
  `faud_After`      longtext            DEFAULT NULL,
  PRIMARY KEY (`faud_ID`),
  KEY `idx_faud_Entity` (`faud_EntityType`, `faud_EntityId`),
  KEY `idx_faud_Date`   (`faud_Date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `canadian_receipt_cdr` (
  `cdr_ID`              int(11) unsigned     NOT NULL AUTO_INCREMENT,
  `cdr_Serial`          varchar(40)          NOT NULL,
  `cdr_FamID`           mediumint(9) unsigned DEFAULT NULL,
  `cdr_Year`            smallint(6)          NOT NULL,
  `cdr_Kind`            varchar(10)          NOT NULL,
  `cdr_Origin`          varchar(10)          NOT NULL,
  `cdr_Revision`        smallint(6)          NOT NULL DEFAULT 1,
  `cdr_State`           varchar(10)          NOT NULL,
  `cdr_ActiveAnnualKey` varchar(24)          DEFAULT NULL,
  `cdr_DonorName`       varchar(300)         NOT NULL,
  `cdr_Snapshot`        longtext             NOT NULL,
  `cdr_GrossCents`      bigint(20)           NOT NULL,
  `cdr_AdvantageCents`  bigint(20)           NOT NULL DEFAULT 0,
  `cdr_EligibleCents`   bigint(20)           NOT NULL,
  `cdr_IssueDate`       date                 NOT NULL,
  `cdr_Signer`          varchar(255)         NOT NULL DEFAULT '',
  `cdr_SignatureSha256` char(64)             DEFAULT NULL,
  `cdr_TemplateVersion` varchar(20)          NOT NULL,
  `cdr_ReplacesID`      int(11) unsigned     DEFAULT NULL,
  `cdr_ReplaceReason`   varchar(500)         DEFAULT NULL,
  `cdr_PreparedBy`      int(11)              NOT NULL,
  `cdr_PreparedAt`      datetime             NOT NULL,
  `cdr_IssuedBy`        int(11)              DEFAULT NULL,
  `cdr_IssuedAt`        datetime             DEFAULT NULL,
  `cdr_CancelledBy`     int(11)              DEFAULT NULL,
  `cdr_CancelledAt`     datetime             DEFAULT NULL,
  `cdr_CancelReason`    varchar(500)         DEFAULT NULL,
  `cdr_PdfRef`          varchar(120)         DEFAULT NULL,
  `cdr_PdfSha256`       char(64)             DEFAULT NULL,
  `cdr_IdempotencyKey`  char(64)             DEFAULT NULL,
  `cdr_Evidence`        varchar(1000)        DEFAULT NULL,
  PRIMARY KEY (`cdr_ID`),
  UNIQUE KEY `cdr_Serial_uidx` (`cdr_Serial`),
  UNIQUE KEY `cdr_ActiveAnnualKey_uidx` (`cdr_ActiveAnnualKey`),
  UNIQUE KEY `cdr_IdempotencyKey_uidx` (`cdr_IdempotencyKey`),
  KEY `cdr_FamYear_idx` (`cdr_FamID`, `cdr_Year`),
  KEY `cdr_Year_idx` (`cdr_Year`),
  KEY `cdr_ReplacesID_idx` (`cdr_ReplacesID`),
  CONSTRAINT `canadian_receipt_cdr_FK_family` FOREIGN KEY (`cdr_FamID`)
    REFERENCES `family_fam` (`fam_ID`) ON DELETE SET NULL,
  CONSTRAINT `canadian_receipt_cdr_FK_replaces` FOREIGN KEY (`cdr_ReplacesID`)
    REFERENCES `canadian_receipt_cdr` (`cdr_ID`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `canadian_receipt_source_cdrs` (
  `cdrs_ID`          int(11) unsigned NOT NULL AUTO_INCREMENT,
  `cdrs_cdr_ID`      int(11) unsigned NOT NULL,
  `cdrs_plg_ID`      mediumint(9)     NOT NULL,
  `cdrs_ActivePlgID` mediumint(9)     DEFAULT NULL,
  `cdrs_GroupKey`    varchar(64)      DEFAULT NULL,
  `cdrs_Date`        date             DEFAULT NULL,
  `cdrs_Cents`       bigint(20)       NOT NULL,
  PRIMARY KEY (`cdrs_ID`),
  UNIQUE KEY `cdrs_ActivePlgID_uidx` (`cdrs_ActivePlgID`),
  KEY `cdrs_cdr_ID_idx` (`cdrs_cdr_ID`),
  KEY `cdrs_plg_ID_idx` (`cdrs_plg_ID`),
  CONSTRAINT `canadian_receipt_source_cdrs_FK_receipt` FOREIGN KEY (`cdrs_cdr_ID`)
    REFERENCES `canadian_receipt_cdr` (`cdr_ID`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `canadian_receipt_event_cdre` (
  `cdre_ID`         bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `cdre_cdr_ID`     int(11) unsigned    DEFAULT NULL,
  `cdre_Year`       smallint(6)         DEFAULT NULL,
  `cdre_Date`       datetime            NOT NULL,
  `cdre_ActorPerId` int(11)             NOT NULL,
  `cdre_Action`     varchar(20)         NOT NULL,
  `cdre_Detail`     varchar(500)        DEFAULT NULL,
  PRIMARY KEY (`cdre_ID`),
  KEY `cdre_cdr_ID_idx` (`cdre_cdr_ID`),
  KEY `cdre_Date_idx` (`cdre_Date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `canadian_receipt_year_cdry` (
  `cdry_Year`         smallint(6)   NOT NULL,
  `cdry_ReconciledBy` int(11)       NOT NULL,
  `cdry_ReconciledAt` datetime      NOT NULL,
  `cdry_Note`         varchar(1000) DEFAULT NULL,
  PRIMARY KEY (`cdry_Year`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `person_per` ADD CONSTRAINT `fk_person_family` FOREIGN KEY (`per_fam_ID`) REFERENCES `family_fam` (`fam_ID`) ON DELETE SET NULL;
ALTER TABLE `person_custom` ADD CONSTRAINT `fk_person_custom_owner` FOREIGN KEY (`per_ID`) REFERENCES `person_per` (`per_ID`) ON DELETE CASCADE;
ALTER TABLE `family_custom` ADD CONSTRAINT `fk_family_custom_owner` FOREIGN KEY (`fam_ID`) REFERENCES `family_fam` (`fam_ID`) ON DELETE CASCADE;
ALTER TABLE `whycame_why` ADD CONSTRAINT `fk_why_person` FOREIGN KEY (`why_per_ID`) REFERENCES `person_per` (`per_ID`) ON DELETE CASCADE;
ALTER TABLE `property_pro` ADD CONSTRAINT `fk_property_type` FOREIGN KEY (`pro_prt_ID`) REFERENCES `propertytype_prt` (`prt_ID`) ON DELETE RESTRICT;
ALTER TABLE `record2property_r2p` ADD CONSTRAINT `fk_assignment_property` FOREIGN KEY (`r2p_pro_ID`) REFERENCES `property_pro` (`pro_ID`) ON DELETE CASCADE;
ALTER TABLE `user_usr` ADD CONSTRAINT `fk_user_person` FOREIGN KEY (`usr_per_ID`) REFERENCES `person_per` (`per_ID`) ON DELETE CASCADE;
ALTER TABLE `userconfig_ucfg` ADD CONSTRAINT `fk_userconfig_user` FOREIGN KEY (`ucfg_per_id`) REFERENCES `user_usr` (`usr_per_ID`) ON DELETE CASCADE;
-- Event relationships. Count IDs are historical snapshot identifiers.
ALTER TABLE `event_attend` ADD CONSTRAINT `fk_event_attend_event_id` FOREIGN KEY (`event_id`) REFERENCES `events_event` (`event_id`) ON DELETE CASCADE;
ALTER TABLE `event_attend` ADD CONSTRAINT `fk_event_attend_person_id` FOREIGN KEY (`person_id`) REFERENCES `person_per` (`per_ID`) ON DELETE RESTRICT;
ALTER TABLE `event_audience` ADD CONSTRAINT `fk_event_audience_event_id` FOREIGN KEY (`event_id`) REFERENCES `events_event` (`event_id`) ON DELETE CASCADE;
ALTER TABLE `event_audience` ADD CONSTRAINT `fk_event_audience_group_id` FOREIGN KEY (`group_id`) REFERENCES `group_grp` (`grp_ID`) ON DELETE CASCADE;
ALTER TABLE `calendar_events` ADD CONSTRAINT `fk_calendar_events_calendar_id` FOREIGN KEY (`calendar_id`) REFERENCES `calendars` (`calendar_id`) ON DELETE CASCADE;
ALTER TABLE `calendar_events` ADD CONSTRAINT `fk_calendar_events_event_id` FOREIGN KEY (`event_id`) REFERENCES `events_event` (`event_id`) ON DELETE CASCADE;
ALTER TABLE `events_event` ADD CONSTRAINT `fk_events_event_event_type` FOREIGN KEY (`event_type`) REFERENCES `event_types` (`type_id`) ON DELETE RESTRICT;
ALTER TABLE `events_event` ADD CONSTRAINT `fk_events_event_location_id` FOREIGN KEY (`location_id`) REFERENCES `locations` (`location_id`) ON DELETE RESTRICT;
ALTER TABLE `events_event` ADD CONSTRAINT `fk_events_event_primary_contact_person_id` FOREIGN KEY (`primary_contact_person_id`) REFERENCES `person_per` (`per_ID`) ON DELETE SET NULL;
ALTER TABLE `events_event` ADD CONSTRAINT `fk_events_event_secondary_contact_person_id` FOREIGN KEY (`secondary_contact_person_id`) REFERENCES `person_per` (`per_ID`) ON DELETE SET NULL;
ALTER TABLE `event_types` ADD CONSTRAINT `fk_event_types_type_grpid` FOREIGN KEY (`type_grpid`) REFERENCES `group_grp` (`grp_ID`) ON DELETE SET NULL;
ALTER TABLE `kioskassginment_kasm` ADD CONSTRAINT `fk_kioskassginment_kasm_kasm_kdevId` FOREIGN KEY (`kasm_kdevId`) REFERENCES `kioskdevice_kdev` (`kdev_ID`) ON DELETE CASCADE;
ALTER TABLE `kioskassginment_kasm` ADD CONSTRAINT `fk_kioskassginment_kasm_kasm_EventId` FOREIGN KEY (`kasm_EventId`) REFERENCES `events_event` (`event_id`) ON DELETE RESTRICT;
ALTER TABLE `eventcountnames_evctnm` ADD CONSTRAINT `fk_eventcountnames_evctnm_evctnm_eventtypeid` FOREIGN KEY (`evctnm_eventtypeid`) REFERENCES `event_types` (`type_id`) ON DELETE CASCADE;
ALTER TABLE `eventcounts_evtcnt` ADD CONSTRAINT `fk_eventcounts_evtcnt_evtcnt_eventid` FOREIGN KEY (`evtcnt_eventid`) REFERENCES `events_event` (`event_id`) ON DELETE CASCADE;

update version_ver set ver_update_end = now();

CREATE TABLE `expense_category_ecat` (
  `ecat_ID` int unsigned NOT NULL AUTO_INCREMENT,
  `ecat_Name` varchar(50) NOT NULL,
  `ecat_Active` tinyint(1) NOT NULL DEFAULT 1,
  `ecat_Order` int NOT NULL DEFAULT 0,
  `ecat_fun_ID` tinyint(3) DEFAULT NULL,
  PRIMARY KEY (`ecat_ID`),
  UNIQUE KEY `expense_category_name_uidx` (`ecat_Name`),
  KEY `expense_category_fund_idx` (`ecat_fun_ID`),
  CONSTRAINT `fk_expense_category_fund` FOREIGN KEY (`ecat_fun_ID`) REFERENCES `donationfund_fun` (`fun_ID`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `expense_exp` (
  `exp_ID` int unsigned NOT NULL AUTO_INCREMENT,
  `exp_Status` varchar(20) NOT NULL DEFAULT 'paid',
  `exp_Date` date NOT NULL,
  `exp_Payee` varchar(100) NOT NULL,
  `exp_ecat_ID` int unsigned NOT NULL,
  `exp_fun_ID` tinyint(3) DEFAULT NULL,
  `exp_Amount` decimal(10,2) NOT NULL,
  `exp_Description` varchar(255) NOT NULL DEFAULT '',
  `exp_Method` varchar(20) DEFAULT NULL,
  `exp_Reference` varchar(100) DEFAULT NULL,
  `exp_PaidDate` date DEFAULT NULL,
  `exp_Version` int unsigned NOT NULL DEFAULT 1,
  `exp_CreatedDate` datetime NOT NULL,
  `exp_EnteredBy` mediumint(9) unsigned NOT NULL,
  PRIMARY KEY (`exp_ID`),
  KEY `expense_status_idx` (`exp_Status`),
  KEY `expense_date_idx` (`exp_Date`),
  KEY `expense_category_idx` (`exp_ecat_ID`),
  KEY `expense_fund_idx` (`exp_fun_ID`),
  CONSTRAINT `fk_expense_category` FOREIGN KEY (`exp_ecat_ID`) REFERENCES `expense_category_ecat` (`ecat_ID`) ON DELETE RESTRICT,
  CONSTRAINT `fk_expense_fund` FOREIGN KEY (`exp_fun_ID`) REFERENCES `donationfund_fun` (`fun_ID`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `export_job_exj` (
  `exj_ID` int unsigned NOT NULL AUTO_INCREMENT,
  `exj_usr_ID` mediumint(9) unsigned NOT NULL,
  `exj_Kind` varchar(64) NOT NULL,
  `exj_Title` varchar(255) NOT NULL,
  `exj_Status` varchar(20) NOT NULL,
  `exj_Payload` longtext DEFAULT NULL,
  `exj_Filename` varchar(255) NOT NULL DEFAULT '',
  `exj_ContentType` varchar(127) NOT NULL DEFAULT '',
  `exj_StorageName` char(32) DEFAULT NULL,
  `exj_Error` varchar(500) DEFAULT NULL,
  `exj_Attempts` tinyint unsigned NOT NULL DEFAULT 0,
  `exj_Notified` tinyint unsigned NOT NULL DEFAULT 0,
  `exj_Created` datetime NOT NULL,
  `exj_Started` datetime DEFAULT NULL,
  `exj_Finished` datetime DEFAULT NULL,
  PRIMARY KEY (`exj_ID`),
  KEY `export_job_user_created_idx` (`exj_usr_ID`, `exj_Created`),
  KEY `export_job_status_idx` (`exj_Status`),
  CONSTRAINT `fk_export_job_user` FOREIGN KEY (`exj_usr_ID`) REFERENCES `user_usr` (`usr_per_ID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `expense_category_ecat` (`ecat_Name`, `ecat_Order`) VALUES
  ('Ministry Supplies', 1),
  ('Food and Hospitality', 2),
  ('Building and Utilities', 3),
  ('Office', 4),
  ('Events', 5),
  ('Missions and Outreach', 6),
  ('Other', 7);

CREATE TABLE `canadian_gift_review_cgr` (
  `cgr_ID` int unsigned NOT NULL AUTO_INCREMENT,
  `cgr_FamID` mediumint(9) unsigned NOT NULL,
  `cgr_Year` smallint NOT NULL,
  `cgr_ReceivedOn` date NOT NULL,
  `cgr_GrossCents` bigint NOT NULL,
  `cgr_AdvantageCents` bigint DEFAULT NULL,
  `cgr_Description` varchar(500) NOT NULL,
  `cgr_Evidence` varchar(500) NOT NULL,
  `cgr_VerifiedBy` int NOT NULL,
  `cgr_VerifiedAt` datetime NOT NULL,
  PRIMARY KEY (`cgr_ID`),
  KEY `cgr_FamYear_idx` (`cgr_FamID`, `cgr_Year`),
  CONSTRAINT `cgr_FK_family` FOREIGN KEY (`cgr_FamID`) REFERENCES `family_fam` (`fam_ID`) ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE `canadian_gift_source_cgs` (
  `cgs_PlgID` mediumint(9) NOT NULL,
  `cgs_GiftID` int unsigned NOT NULL,
  `cgs_Fingerprint` char(64) NOT NULL,
  PRIMARY KEY (`cgs_PlgID`),
  KEY `cgs_GiftID_idx` (`cgs_GiftID`),
  CONSTRAINT `cgs_FK_gift` FOREIGN KEY (`cgs_GiftID`) REFERENCES `canadian_gift_review_cgr` (`cgr_ID`) ON DELETE CASCADE,
  CONSTRAINT `cgs_FK_payment` FOREIGN KEY (`cgs_PlgID`) REFERENCES `pledge_plg` (`plg_plgID`) ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
