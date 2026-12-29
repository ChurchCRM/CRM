
/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;

-- Test data only. The schema comes from src/mysql/install/Install.sql, which the test
-- database loads first (docker/docker-compose.yaml). The seed builds on the rows
-- Install.sql ships: fixture rows are added on top, and the few defaults the specs need
-- changed are updated in place. A table Install.sql pre-fills is deleted only where the
-- fixtures replace its contents outright (eventcountnames_evctnm, property_pro,
-- user_usr). Custom-field columns and groupprop_* tables are created by the app at run
-- time, so they are created here. Refresh with: mariadb-dump --no-create-info
-- --complete-insert --order-by-primary --skip-comments

DELETE FROM `eventcountnames_evctnm`;
DELETE FROM `property_pro`;
DELETE FROM `user_role_uro`;
DELETE FROM `user_usr`;

ALTER TABLE `person_custom` ADD COLUMN `c1` mediumint(9) DEFAULT NULL, ADD COLUMN `c2` varchar(50) DEFAULT NULL, ADD COLUMN `c3` varchar(100) DEFAULT NULL, ADD COLUMN `c4` tinyint(4) DEFAULT NULL, ADD COLUMN `c5` varchar(100) DEFAULT NULL, ADD COLUMN `c6` date DEFAULT NULL, ADD COLUMN `c7` text DEFAULT NULL, ADD COLUMN `c8` year(4) DEFAULT NULL, ADD COLUMN `c9` enum('false','true') DEFAULT NULL, ADD COLUMN `c10` enum('winter','spring','summer','fall') DEFAULT NULL, ADD COLUMN `c11` int(11) DEFAULT NULL, ADD COLUMN `c12` decimal(10,2) DEFAULT NULL, ADD COLUMN `c13` varchar(30) DEFAULT NULL;
ALTER TABLE `family_custom` ADD COLUMN `c1` mediumint(9) DEFAULT NULL, ADD COLUMN `c2` varchar(30) DEFAULT NULL, ADD COLUMN `c3` enum('winter','spring','summer','fall') DEFAULT NULL, ADD COLUMN `c4` tinyint(4) DEFAULT NULL, ADD COLUMN `c5` varchar(100) DEFAULT NULL, ADD COLUMN `c6` decimal(10,2) DEFAULT NULL, ADD COLUMN `c7` text DEFAULT NULL, ADD COLUMN `c8` year(4) DEFAULT NULL, ADD COLUMN `c9` enum('false','true') DEFAULT NULL, ADD COLUMN `c10` int(11) DEFAULT NULL, ADD COLUMN `c11` date DEFAULT NULL;

CREATE TABLE `groupprop_2` (
  `per_ID` mediumint(8) unsigned NOT NULL DEFAULT 0,
  `c1` date DEFAULT NULL,
  `c2` tinyint(4) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE `groupprop_23` (
  `per_ID` mediumint(8) unsigned NOT NULL DEFAULT 0,
  `c1` year(4) DEFAULT NULL,
  PRIMARY KEY (`per_ID`),
  UNIQUE KEY `per_ID` (`per_ID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE `groupprop_17` (
  `per_ID` mediumint(8) unsigned NOT NULL DEFAULT 0,
  `c1` enum('false','true') DEFAULT NULL,
  `c2` tinyint(4) DEFAULT NULL,
  `c3` int(11) DEFAULT NULL,
  `c4` varchar(100) DEFAULT NULL,
  `c6` date DEFAULT NULL,
  `c7` varchar(100) DEFAULT NULL,
  `c8` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE `groupprop_25` (
  `per_ID` mediumint(8) unsigned NOT NULL DEFAULT 0,
  `c1` enum('false','true') DEFAULT NULL,
  `c2` int(11) DEFAULT NULL,
  `c3` date DEFAULT NULL,
  PRIMARY KEY (`per_ID`),
  UNIQUE KEY `per_ID` (`per_ID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE `groupprop_20` (
  `per_ID` mediumint(8) unsigned NOT NULL DEFAULT 0,
  `c1` date DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE `groupprop_11` (
  `per_ID` mediumint(8) unsigned NOT NULL DEFAULT 0,
  `c1` date DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE `groupprop_7` (
  `per_ID` mediumint(8) unsigned NOT NULL DEFAULT 0,
  `c1` date DEFAULT NULL,
  `c2` tinyint(4) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE `groupprop_13` (
  `per_ID` mediumint(8) unsigned NOT NULL DEFAULT 0,
  `c1` date DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE `groupprop_1` (
  `per_ID` mediumint(8) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`per_ID`),
  UNIQUE KEY `per_ID` (`per_ID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE `groupprop_45` (
  `per_ID` mediumint(8) unsigned NOT NULL DEFAULT 0,
  `c1` date DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE `groupprop_47` (
  `per_ID` mediumint(8) unsigned NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE `groupprop_6` (
  `per_ID` mediumint(8) unsigned NOT NULL DEFAULT 0,
  `c1` date DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE `groupprop_9` (
  `per_ID` mediumint(8) unsigned NOT NULL DEFAULT 0,
  `c1` tinyint(4) DEFAULT NULL,
  `c2` date DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE `groupprop_49` (
  `per_ID` mediumint(8) unsigned NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


INSERT INTO `calendar_events` (`calendar_id`, `event_id`) VALUES (2,1),
(2,2),
(2,3);

INSERT INTO `calendars` (`calendar_id`, `name`, `accesstoken`, `foregroundColor`, `backgroundColor`, `ministry_id`) VALUES (3,'Choir Rehearsals',NULL,'FA8072','212F3D',NULL),
(4,'Community Outreach',NULL,'FA8072','212F3D',NULL),
(5,'Facility Bookings',NULL,'FA8072','212F3D',NULL),
(6,'Youth Ministry',NULL,'FFFFFF','795548',NULL);

INSERT INTO `config_cfg` (`cfg_name`, `cfg_value`) VALUES ('bAllowPrereleaseUpgrade',''),
('sInstallDataProfile','test'),
('sSystemID','dev-churchcrm-testing'),
('bEnableExternalCalendarAPI',''),
('bEnableNonDeductible',''),
('bEnableSelfRegistration','1'),
('bForceUppercaseZip',''),
('bHideFamilyNewsletter',''),
('bHideFriendDate',''),
('bHideLatLon',''),
('bHideWeddingDate',''),
('bPHPMailerAutoTLS',''),
('bRequire2FA',''),
('bSearchIncludeFamilyCustomProperties',''),
('bSendUserDeletedEmail',''),
('bSMTPAuth','0'),
('bUseDonationEnvelopes',''),
('bUseScannedChecks',''),
('iChurchLatitude','39.1111974'),
('iChurchLongitude','-94.5838009'),
('iMaxFailedLoginsPerIP','1000'),
('iMemberSignInRequestsPerIP','1000'),
('IncludeDataInNewPersonNotifications',''),
('plugin.external-backup.enabled','0'),
('plugin.holidays.categories','official,religious'),
('plugin.holidays.countries','USA'),
('plugin.holidays.enabled','1'),
('sChurchAddress','123 Main St'),
('sChurchChkAcctNum','111111111'),
('sChurchCity','Kansas City'),
('sChurchCountry','United States'),
('sChurchEmail','demo@churchcrm.io'),
('sChurchFacebook','https://www.facebook.com/getChurchCRM'),
('sChurchInstagram','https://www.instagram.com/getchurchcrm/'),
('sChurchName','Main St. Cathedral'),
('sChurchPhone','555 123 4234'),
('sChurchState','MO'),
('sChurchTaxId','47-3829156'),
('sChurchWebSite','https://churchcrm.io'),
('sChurchX','https://x.com/getChurchCRM'),
('sChurchYouTube','https://www.youtube.com/@getChurchCRM'),
('sChurchZip','64106'),
('sConfirmSigner','Elder Joe Smith'),
('sDefaultCity','Kansas City'),
('sDefaultCountry','United States'),
('sDefaultState','MO'),
('sDirectoryDisclaimer1','Every effort was made to insure the accuracy of this directory.  If there are any errors or omissions, please contact the church office.This directory is for the use of the people of'),
('sGeocoderProviders',''),
('sLogLevel','200'),
('sPHPMailerSMTPSecure',''),
('sPledgeSummary2','as of'),
('sReminderSigner','Elder Joe Smith'),
('sSMTPHost','mailserver:1025'),
('sSMTPPass',''),
('sSMTPUser',''),
('sTaxSigner','Elder Joe Smith'),
('sTimeZone','America/Detroit'),
('sTwoFASecretKey','ChangeThisToASecureRandomStringBeforeUse');

-- Install.sql ships iDoNotEmailPropertyId=4, pointing at its own Do Not Email property.
-- The seed moves that property to id 31 (see property_pro), so point the config at it.
UPDATE `config_cfg` SET `cfg_value` = '31' WHERE `cfg_name` = 'iDoNotEmailPropertyId';

-- A new install is roles-only. The seeded logins carry V1 permission flags, so the seed keeps the default mode.
DELETE FROM `config_cfg` WHERE `cfg_name` = 'sAuthorizationMode';

INSERT INTO `deposit_dep` (`dep_ID`, `dep_Date`, `dep_Comment`, `dep_EnteredBy`, `dep_Closed`, `dep_Type`) VALUES (1,'2025-12-13','Sunday offering',NULL,0,'Bank'),
(2,'2018-02-18','Sunday offering',NULL,0,'Bank'),
(3,'2018-02-25','Sunday offering',NULL,0,'Bank'),
(4,'2018-03-04','Sunday offering',NULL,0,'Bank'),
(5,'2018-03-11','Sunday offering',NULL,0,'Bank'),
(6,'2021-04-25','Sunday offering',NULL,0,'Bank'),
(7,'2021-04-25','Sunday offering',NULL,0,'Bank'),
(8,'2021-04-25','Sunday offering',NULL,0,'Bank'),
(9,'2021-04-25','Sunday offering',NULL,0,'Bank'),
(10,'2021-04-25','Sunday offering',NULL,0,'Bank'),
(11,'2021-04-25','Sunday offering',NULL,0,'Bank'),
(12,'2021-04-25','Sunday offering',NULL,0,'Bank'),
(13,'2021-04-25','Sunday offering',NULL,0,'Bank'),
(14,'2021-04-25','Sunday offering',NULL,0,'Bank'),
(15,'2021-04-25','Sunday offering',NULL,0,'Bank'),
(16,'2021-04-25','Sunday offering',NULL,0,'Bank'),
(17,'2021-04-25','Sunday offering',NULL,0,'Bank'),
(18,'2021-04-25','Sunday offering',NULL,0,'Bank'),
(20,'2025-12-13','Sunday offering',NULL,0,'Bank'),
(21,'2025-12-13','Sunday offering',NULL,0,'Bank');


INSERT INTO `donationfund_fun` (`fun_ID`, `fun_Active`, `fun_Name`, `fun_Description`, `fun_Order`, `fun_Category`) VALUES (2,'true','New Building Fund','',2,NULL),
(3,'true','Music Ministry','',3,NULL);

INSERT INTO `email_log_eml` (`eml_ID`, `eml_per_ID`, `eml_fam_ID`, `eml_usr_ID`, `eml_Address`, `eml_Kind`, `eml_Subject`, `eml_Body`, `eml_Status`, `eml_Error`, `eml_MessageID`, `eml_DateSent`, `eml_Batch`, `eml_Attempts`, `eml_NextAttempt`) VALUES (1,2,NULL,1,'mathew.campbell@example.com','composer','Welcome to the choir','<p>Dear Mathew,</p><p>Practice is on Thursdays at 7pm.</p>','sent',NULL,'<seed-1@churchcrm.test>','2026-08-01 10:00:00',NULL,1,NULL),
(2,2,NULL,NULL,'mathew.campbell@example.com','birthday','Happy Birthday from Main St. Cathedral',NULL,'sent',NULL,'<seed-2@churchcrm.test>','2026-06-15 06:00:00',NULL,1,NULL),
(3,2,1,NULL,'mathew.campbell@example.com','verify','Please confirm your family details',NULL,'sent',NULL,'<seed-3@churchcrm.test>','2026-05-02 09:30:00',NULL,1,NULL),
(4,2,NULL,1,'mathew.campbell@example.com','composer','Potluck this Sunday','<p>Dear Mathew,</p><p>Bring a dish to share.</p>','failed','SMTP Error: Could not connect to SMTP host.',NULL,'2026-04-20 14:15:00',NULL,1,NULL),
(5,2,NULL,1,'mathew.campbell@example.com','composer','Thank you for serving','<p>Dear Mathew,</p><p>Thank you for helping on Sunday.</p>','sent',NULL,'<seed-5@churchcrm.test>','2026-03-10 08:45:00',NULL,1,NULL),
(6,2,NULL,1,'mathew.campbell@example.com','composer','Oldest message','<p>Dear Mathew,</p><p>This is the sixth and oldest seeded message.</p>','sent',NULL,'<seed-6@churchcrm.test>','2026-02-01 08:00:00',NULL,1,NULL),
(7,3,NULL,NULL,'tony.wade@example.com','account.reset-token','Reset your ChurchCRM password',NULL,'sent',NULL,'<seed-7@churchcrm.test>','2026-07-04 12:00:00',NULL,1,NULL),
(8,100,NULL,1,'lena.walker@example.com','composer','Seeded failed message for Lena','<p>Dear Lena,</p><p>This one never went out.</p>','failed','SMTP Error: Could not connect to SMTP host.',NULL,'2026-03-01 09:00:00',NULL,1,NULL),
(9,100,NULL,NULL,'lena.walker@example.com','birthday','Seeded skipped birthday greeting for Lena',NULL,'skipped',NULL,NULL,'2026-03-02 06:00:00',NULL,0,NULL),
(10,3,NULL,NULL,'kind@example.com','volunteerassignment','Seeded volunteer assignment',NULL,'skipped',NULL,NULL,'2000-01-01 00:00:00',NULL,0,NULL),
(11,3,NULL,NULL,'kind@example.com','volunteerhelpoffer','Seeded offer to help',NULL,'skipped',NULL,NULL,'2000-01-01 00:00:00',NULL,0,NULL),
(12,3,NULL,NULL,'kind@example.com','email','Seeded email of no known kind',NULL,'skipped',NULL,NULL,'2000-01-01 00:00:00',NULL,0,NULL);

INSERT INTO `event_attend` (`attend_id`, `event_id`, `person_id`, `checkin_date`, `checkin_id`, `checkout_date`, `checkout_id`) VALUES (1,3,104,'2017-04-15 17:23:46',26,NULL,NULL);


INSERT INTO `eventcountnames_evctnm` (`evctnm_countid`, `evctnm_eventtypeid`, `evctnm_countname`) VALUES (1,1,'Total'),
(2,1,'Members'),
(3,1,'Visitors'),
(4,2,'Total'),
(5,2,'Members'),
(6,2,'Visitors');

INSERT INTO `eventcounts_evtcnt` (`evtcnt_eventid`, `evtcnt_countid`, `evtcnt_countname`, `evtcnt_countcount`, `evtcnt_notes`) VALUES (1,4,'Total',25,''),
(1,5,'Members',10,''),
(1,6,'Visitors',0,''),
(2,1,'Total',100,''),
(2,2,'Members',0,''),
(2,3,'Visitors',0,''),
(3,4,'Total',100,''),
(3,5,'Members',0,''),
(3,6,'Visitors',0,'');

INSERT INTO `events_event` (`event_id`, `event_type`, `event_title`, `event_desc`, `event_text`, `event_start`, `event_end`, `inactive`, `location_id`, `secondary_contact_person_id`, `event_ministry_id`, `primary_contact_person_id`, `event_url`) VALUES (1,2,'Sunday School Class Changes','This is when the students move to new classes','','2016-11-20 12:30:00','2016-11-20 13:30:00',0,NULL,NULL,NULL,NULL,NULL),
(2,1,'Christmas Service','Candlelight Christmas service','','2016-12-24 22:30:00','2016-12-25 01:30:00',0,NULL,NULL,NULL,NULL,NULL),
(3,2,'Summer Camp','Summer Camp','','2017-06-06 09:30:00','2017-06-11 09:30:00',0,NULL,2,NULL,1,NULL);

INSERT INTO `family_custom` (`fam_ID`, `c1`, `c2`, `c3`, `c4`) VALUES (4,NULL,NULL,NULL,NULL),
(10,79,'9999000000','spring',NULL),
(21,NULL,NULL,NULL,2);

INSERT INTO `family_custom_master` (`fam_custom_Order`, `fam_custom_Field`, `fam_custom_Name`, `fam_custom_Special`, `fam_custom_FieldSec`, `type_ID`) VALUES (1,'c1','Sponsor',9,1,9),
(2,'c2','Emergency Phone',NULL,1,11),
(3,'c3','Vacation Season',NULL,1,7),
(4,'c4','Family Custom Drop Down List',25,1,12);

-- Mixed-type, mixed-security custom fields for permission tests. FieldSec options (list 5):
-- 1 bAll, 2 bAdmin, 4 bEditRecords, 7 bManageGroups, 8 bFinance, 9 bNotes.
INSERT INTO `family_custom_master` (`fam_custom_Order`, `fam_custom_Field`, `fam_custom_Name`, `fam_custom_Special`, `fam_custom_FieldSec`, `type_ID`) VALUES
(5,'c5','Envelope Audit Note',NULL,8,4),
(6,'c6','Pledge Campaign Amount',NULL,8,10),
(7,'c7','Home Visit Notes',NULL,9,5),
(8,'c8','Family Since Year',NULL,1,6),
(9,'c9','Newsletter By Mail',NULL,7,1),
(10,'c10','Housing Support Level',NULL,2,8),
(11,'c11','Last Home Visit',NULL,4,2);
INSERT INTO `family_custom` (`fam_ID`, `c5`, `c6`, `c7`, `c8`, `c9`, `c10`, `c11`) VALUES
(1,'Envelope audit 2026',600.00,'Home visit due in spring.',2001,'true',2,'2026-03-15')
ON DUPLICATE KEY UPDATE `c5`=VALUES(`c5`), `c6`=VALUES(`c6`), `c7`=VALUES(`c7`), `c8`=VALUES(`c8`), `c9`=VALUES(`c9`), `c10`=VALUES(`c10`), `c11`=VALUES(`c11`);

INSERT INTO `family_fam` (`fam_ID`, `fam_Name`, `fam_Address1`, `fam_Address2`, `fam_City`, `fam_State`, `fam_Zip`, `fam_Country`, `fam_SecondAddress1`, `fam_SecondAddress2`, `fam_SecondCity`, `fam_SecondState`, `fam_SecondZip`, `fam_SecondCountry`, `fam_SecondIsMailing`, `fam_HomePhone`, `fam_WeddingDate`, `fam_DateEntered`, `fam_DateLastEdited`, `fam_EnteredBy`, `fam_EditedBy`, `fam_scanCheck`, `fam_scanCredit`, `fam_SendNewsLetter`, `fam_DateDeactivated`, `fam_Latitude`, `fam_Longitude`, `fam_Envelope`, `fam_NeedsReview`) VALUES (1,'Campbell','3259 Daisy Dr','','Denton','AR','','United States',NULL,NULL,NULL,NULL,NULL,NULL,0,'(728) 139-0768',NULL,'2009-12-25 07:19:06','2016-11-19 15:50:57',1,1,NULL,NULL,'FALSE',NULL,33.174318,-97.0673599,0,0),
(2,'Hart','4878 Valley View Ln','','Grand Rapids','ND','','United States',NULL,NULL,NULL,NULL,NULL,NULL,0,'(042) 989-4488',NULL,'2009-04-13 01:17:12','2016-11-19 15:53:10',1,1,NULL,NULL,'FALSE',NULL,47.9132828,-97.0864844,0,0),
(3,'Lewis','2379 Northaven Rd','','Detroit','WV','','United States',NULL,NULL,NULL,NULL,NULL,NULL,0,'(609) 441-0871','2010-02-10','2007-11-19 10:08:41','2017-04-15 17:21:40',1,1,NULL,NULL,'FALSE',NULL,NULL,NULL,0,0),
(4,'Ray','4212 Parker Rd','','Chesapeake','WI','','US',NULL,NULL,NULL,NULL,NULL,NULL,0,'(220) 345-1335',NULL,'2003-10-14 16:05:17','2021-04-25 21:36:43',1,1,NULL,NULL,'FALSE','2017-04-15',36.7001267,-76.2568083,0,0),
(5,'Smith','5572 Robinson Rd','','Santa Clarita','KY','','United States',NULL,NULL,NULL,NULL,NULL,NULL,0,'(886) 863-1106','2016-09-12','2007-09-14 23:32:06','2017-04-15 17:22:04',1,1,NULL,NULL,'FALSE',NULL,NULL,NULL,0,0),
(6,'Dixon','6730 Mockingbird Hill','','Roanoke','IL','','United States',NULL,NULL,NULL,NULL,NULL,NULL,0,'(449) 349-7865',NULL,'2013-07-25 20:18:03','2016-11-19 15:52:44',1,1,NULL,NULL,'FALSE',NULL,37.316406,-79.8874658,0,0),
(7,'Stewart','7045 Wycliff Ave','','Gainesville','SD','','United States',NULL,NULL,NULL,NULL,NULL,NULL,0,'(813) 837-2427',NULL,'2011-08-17 04:00:29','2016-11-19 15:56:55',1,1,NULL,NULL,'FALSE',NULL,0,0,0,0),
(9,'Diaz','1158 Harrison Ct','','Hialeah','IA','','United States',NULL,NULL,NULL,NULL,NULL,NULL,0,'(613) 399-6088',NULL,'2013-04-20 15:01:05','2016-11-19 15:52:17',1,1,NULL,NULL,'FALSE',NULL,33.4447804,-112.0542146,0,0),
(10,'Gordon','1255 Brown Terrace','','Louisville','MI','','United States',NULL,NULL,NULL,NULL,NULL,NULL,0,'(215) 006-0420','2011-07-13','2004-09-09 18:40:30','2019-09-11 23:04:11',1,1,NULL,NULL,'FALSE',NULL,NULL,NULL,0,0),
(11,'Newman','5427 Stevens Creek Blvd','','Orlando','MN','','United States',NULL,NULL,NULL,NULL,NULL,NULL,0,'(792) 676-7007',NULL,'2006-10-11 03:51:16','2016-11-19 15:54:22',1,1,NULL,NULL,'FALSE',NULL,46.729553,-94.6858998,0,0),
(12,'Olson','1272 Shady Ln Dr','','Toledo','NE','','United States',NULL,NULL,NULL,NULL,NULL,NULL,0,'(698) 235-3995',NULL,'2014-08-31 04:21:43','2016-11-19 15:54:30',1,1,NULL,NULL,'FALSE',NULL,41.6932406,-83.5833554,0,0),
(13,'Beck','6381 Valwood Pkwy','','Buffalo','ME','','United States',NULL,NULL,NULL,NULL,NULL,NULL,0,'(237) 926-6342','2010-07-22','2007-02-01 16:50:26','2016-11-19 15:49:36',1,1,NULL,NULL,'FALSE',NULL,46.8269852,-68.4858767,0,0),
(14,'Berry','1931 Edwards Rd','','Riverside','PA','','United States',NULL,NULL,NULL,NULL,NULL,NULL,0,'(174) 272-0341',NULL,'2013-10-15 09:25:25','2016-11-19 15:49:57',1,1,NULL,NULL,'FALSE',NULL,40.0537096,-74.94436,0,0),
(16,'Larson','3866 Edwards Rd','','Inglewood','CO','','United States',NULL,NULL,NULL,NULL,NULL,NULL,0,'(663) 858-8880',NULL,'2016-03-01 14:19:32','2016-11-19 15:53:48',1,1,NULL,NULL,'FALSE',NULL,29.3912942,-98.5103497,0,0),
(17,'Cooper','1782 Daisy Dr','','Oxnard','GA','','United States',NULL,NULL,NULL,NULL,NULL,NULL,0,'(718) 878-3276',NULL,'2014-09-26 00:09:54','2016-11-19 15:51:35',1,1,NULL,NULL,'FALSE',NULL,34.2769999,-119.1552968,0,0),
(18,'Riley','1403 Avondale Ave','','Scottsdale','ID','','United States',NULL,NULL,NULL,NULL,NULL,NULL,0,'(055) 343-0760','2010-12-22','2002-04-09 05:31:36','2016-11-19 16:43:48',1,1,NULL,NULL,'FALSE',NULL,33.4351234,-112.3063973,0,0),
(19,'Kennedy','9481 Wycliff Ave','','Long Beach','KY','','United States',NULL,NULL,NULL,NULL,NULL,NULL,0,'(306) 408-4342',NULL,'2014-11-23 09:17:25','2016-11-19 15:53:40',1,1,NULL,NULL,'FALSE',NULL,37.8393332,-84.2700179,0,0),
(20,'Black','4307 Avondale Ave','','Shiloh','CT','','United States',NULL,NULL,NULL,NULL,NULL,NULL,0,'(828) 463-5829',NULL,'2014-05-10 06:07:19','2016-11-19 15:50:25',1,1,NULL,NULL,'FALSE',NULL,33.4250486,-112.3982715,0,0),
(21,'Smith','123 Main St.','','Seattle','WA','98121','US',NULL,NULL,NULL,NULL,NULL,NULL,0,'(206) 555-5555',NULL,'2017-04-15 17:19:26','2021-04-25 09:45:44',-1,1,NULL,NULL,'FALSE',NULL,NULL,NULL,0,1),
(23,'Turner','4590 Maple Ave',NULL,'Austin','TX','78701','US',NULL,NULL,NULL,NULL,NULL,NULL,0,'(512) 555-0148',NULL,'2021-04-25 10:50:11',NULL,-1,0,NULL,NULL,'FALSE',NULL,NULL,NULL,0,1),
(42,'Morris','123 Main St.',NULL,'Kansas City','MO','64106','US',NULL,NULL,NULL,NULL,NULL,NULL,0,'',NULL,'2021-04-25 21:52:35','2025-01-01 00:00:00',-1,0,NULL,NULL,'FALSE',NULL,NULL,NULL,0,1);

INSERT INTO `fundraiser_fr` (`fr_ID`, `fr_date`, `fr_title`, `fr_description`, `fr_EnteredBy`, `fr_EnteredDate`, `fr_EndDate`, `fr_Status`, `fr_GoalAmount`, `fr_Type`, `fr_fund_ID`) VALUES (1,'2016-11-19','2016 Car Wash','Youth Car Wash',1,'2016-11-19',NULL,'Active',NULL,'Auction',NULL),
(2,'2026-02-01','Souper Bowl Sunday Raffle','Canned-food drive raffle held during the Souper Bowl Sunday collection.',1,'2026-02-01',NULL,'Closed',500.00,'Raffle',NULL),
(3,'2026-04-18','Spring Silent Auction','Two-day silent auction dinner benefiting the building campaign.',1,'2026-04-18','2026-04-19','Closed',8000.00,'Silent Auction',2),
(4,'2026-06-15','Vacation Bible School Live Auction','Live-call auction to fund VBS scholarships and supplies.',1,'2026-06-15',NULL,'Closed',6000.00,'Live Auction',1),
(5,'2026-07-15','Summer Harvest Raffle','Ten-day raffle for a handmade quilt, drawn at the summer picnic.',1,'2026-07-15','2026-07-25','Active',1200.00,'Raffle',NULL),
(6,'2026-10-24','Fall Festival Gala','Formal fall fundraising gala with dinner and dancing.',1,'2026-10-24',NULL,'Planning',15000.00,'Gala',2),
(7,'2026-12-05','Christmas Bazaar','Two-day holiday bazaar mixing craft sales, a raffle table, and a bake sale.',1,'2026-12-05','2026-12-06','Planning',4000.00,'Mixed',3);

INSERT INTO `donateditem_di` (`di_ID`, `di_item`, `di_FR_ID`, `di_donor_ID`, `di_buyer_ID`, `di_multibuy`, `di_title`, `di_description`, `di_sellprice`, `di_estprice`, `di_minimum`, `di_materialvalue`, `di_EnteredBy`, `di_EnteredDate`, `di_picture`) VALUES
(1,'A1',3,2,6,0,'Weekend at the church cabin','Two nights at the cabin the church keeps for retreats.',275.00,400.00,150.00,0.00,1,'2026-03-02',NULL),
(2,'A2',3,4,7,0,'Handmade quilt','A queen quilt stitched by the quilting circle.',180.00,250.00,75.00,80.00,1,'2026-03-02',NULL),
(3,'B1',3,5,14,0,'Pie assortment','Four pies baked for the auction dinner.',40.00,60.00,20.00,18.00,1,'2026-03-04',NULL),
(4,'B3',3,5,7,0,'Sunday casserole','A family casserole, delivered the Sunday after the auction.',25.00,30.00,15.00,12.00,1,'2026-03-04',NULL),
(5,'R1',5,4,NULL,0,'Harvest quilt','The quilt drawn at the Thanksgiving potluck.',0.00,300.00,0.00,80.00,1,'2026-10-01',NULL),
(6,'G1',6,5,NULL,0,'Table centerpiece','A seasonal centerpiece for the gala tables.',0.00,75.00,40.00,25.00,1,'2026-09-20',NULL),
(7,'G2',6,2,NULL,0,'Welcome gift basket','Coffee, jam, and a church cookbook.',0.00,50.00,25.00,20.00,1,'2026-09-20',NULL),
(8,'C1',7,4,NULL,1,'Handmade ornaments','Boxed glass ornaments from the youth craft sale.',8.00,12.00,5.00,3.00,1,'2026-11-02',NULL),
(9,'C2',7,5,6,0,'Cocoa mix','A jar of homemade cocoa mix.',12.00,15.00,8.00,4.00,1,'2026-11-02',NULL),
(10,'D1',7,2,NULL,0,'Nativity print','A framed print of the church nativity window.',0.00,45.00,20.00,15.00,1,'2026-11-02',NULL);

INSERT INTO `paddlenum_pn` (`pn_ID`, `pn_fr_ID`, `pn_Num`, `pn_per_ID`) VALUES
(1,3,101,6),
(2,3,102,7),
(3,3,103,14),
(4,3,104,2),
(5,6,12,6),
(6,6,18,14),
(7,7,7,6),
(8,7,8,7);

INSERT INTO `multibuy_mb` (`mb_ID`, `mb_per_ID`, `mb_item_ID`, `mb_count`) VALUES
(1,6,8,4);

INSERT INTO `group_grp` (`grp_ID`, `grp_Type`, `grp_RoleListID`, `grp_DefaultRole`, `grp_Name`, `grp_Description`, `grp_hasSpecialProps`, `grp_active`, `grp_include_email_export`, `grp_ministry_id`) VALUES (1,4,13,2,'Angels class',NULL,0,1,1,NULL),
(2,4,14,2,'Class 1-3',NULL,0,1,1,NULL),
(3,4,15,2,'Class 4-5',NULL,0,1,1,NULL),
(4,4,16,2,'Class 6-7',NULL,0,1,1,NULL),
(5,4,17,2,'High School Class',NULL,0,1,1,NULL),
(6,4,18,2,'Youth Meeting',NULL,0,1,1,NULL),
(7,0,19,1,'Boys Scouts',NULL,0,1,1,NULL),
(8,0,20,1,'Girl Scouts',NULL,0,0,0,NULL),
(9,0,21,1,'Church Board',NULL,0,1,0,NULL),
(10,1,22,1,'Worship Service','',0,1,1,NULL),
(11,0,23,1,'Clergy',NULL,0,1,1,NULL),
(12,0,26,1,'Choir',NULL,0,1,1,NULL),
(13,0,27,1,'Ushers',NULL,0,1,1,NULL),
(14,0,28,1,'Greeters',NULL,0,1,1,NULL),
(15,0,29,1,'Prayer Team',NULL,0,1,1,NULL),
(16,0,30,1,'Men''s Fellowship',NULL,0,1,1,NULL),
(17,0,31,1,'Women''s Fellowship',NULL,0,1,1,NULL),
(18,0,32,1,'Young Adults',NULL,0,1,1,NULL),
(19,0,33,1,'Food Pantry',NULL,0,1,1,NULL),
(20,0,34,1,'Media Team',NULL,0,1,1,NULL),
(21,0,35,1,'Nursery Helpers',NULL,0,1,1,NULL),
(22,0,36,1,'Missions Committee',NULL,0,1,1,NULL),
(23,0,37,1,'Small Group Leaders',NULL,1,1,1,NULL);


INSERT INTO `groupprop_11` (`per_ID`, `c1`) VALUES (26,NULL),
(33,NULL),
(34,NULL),
(37,NULL),
(100,NULL),
(125,NULL),
(134,NULL),
(293,NULL),
(349,NULL),
(374,NULL),
(649,NULL),
(650,NULL);

INSERT INTO `groupprop_13` (`per_ID`, `c1`) VALUES (79,NULL),
(141,NULL),
(240,NULL),
(257,NULL),
(273,NULL),
(295,NULL),
(297,NULL),
(307,NULL),
(322,NULL),
(337,NULL),
(350,NULL),
(370,NULL),
(386,NULL),
(583,NULL),
(654,NULL),
(668,NULL),
(670,NULL),
(671,NULL);

INSERT INTO `groupprop_17` (`per_ID`, `c1`, `c2`, `c3`, `c4`, `c6`, `c7`, `c8`) VALUES (2,NULL,NULL,NULL,NULL,NULL,NULL,NULL),
(4,NULL,4,NULL,NULL,'2014-08-31','Bishop Youssef','Too young'),
(5,NULL,NULL,NULL,NULL,NULL,NULL,NULL),
(26,'true',1,3,'David','2010-10-02','H.G. Bishop David',NULL),
(29,NULL,2,NULL,NULL,'2008-05-17','H.G. Bishop Bola','Asked to be excluded'),
(34,NULL,1,2,NULL,'2009-04-25','H.G. Bishop Abakeer','Asked to be excluded'),
(59,NULL,2,NULL,NULL,NULL,NULL,NULL),
(64,'true',1,1,'Kiriakos','2010-10-02','H.G. Bishop David','Add later'),
(79,NULL,2,NULL,NULL,'1994-07-01','H.G. Bishop Beshoy',NULL),
(88,NULL,1,NULL,'George','1989-04-01','H.G. Bishop Mettaos',NULL),
(89,NULL,2,NULL,NULL,'1995-06-15','H.G. Bishop Tadros',NULL),
(91,NULL,2,NULL,NULL,NULL,NULL,'Fady to get info'),
(97,NULL,2,NULL,NULL,'1995-05-28','H.G. Bishop Samuel',NULL),
(141,NULL,1,5,NULL,'2011-06-01','H.G. Bishop Aghathon',NULL),
(145,NULL,1,NULL,'Mousa','1995-06-26','H.G. Bishop Pisenti','Asked to be excluded'),
(154,NULL,2,NULL,NULL,'1998-07-09','H.G. Bishop Abraam',NULL),
(183,NULL,2,1,'Guirgis','2009-04-25','H.G. Bishop Abakeer',NULL),
(185,NULL,2,NULL,NULL,NULL,NULL,NULL),
(190,NULL,2,NULL,NULL,NULL,NULL,NULL),
(194,NULL,2,NULL,NULL,'1995-06-15','H. G. Bishop Domadius',NULL),
(208,NULL,2,NULL,NULL,'1996-04-14','H.G. Bishop Philoppos',NULL),
(216,'true',1,2,'Abanoub','2010-10-02','H.G. Bishop David',NULL),
(235,'true',1,NULL,'Stefanos','2003-05-17','H.G. Bishop Bola',NULL),
(240,NULL,3,NULL,NULL,NULL,NULL,NULL),
(242,NULL,2,NULL,NULL,'1995-06-24','H.G. Bishop Bola',NULL),
(244,NULL,2,NULL,NULL,'1995-06-14','H.H. Pope Shenouda III',NULL),
(249,NULL,1,NULL,NULL,NULL,'H.G. Bishop Abakeer',NULL),
(257,NULL,2,NULL,NULL,'2004-01-01','H.G. Bishop Bola','Asked to be excluded'),
(285,NULL,2,NULL,'George',NULL,NULL,'Asked to be exclude'),
(293,'true',1,3,NULL,'2009-04-25','H.G. Bishop Abakeer',NULL),
(297,NULL,2,NULL,NULL,NULL,NULL,NULL),
(299,NULL,2,NULL,NULL,NULL,NULL,NULL),
(300,NULL,3,2,NULL,'2008-05-17','H.G. Bishop Bola',NULL),
(301,NULL,4,5,NULL,'2013-10-19','H.G. Bishop Sarafem','Too young'),
(303,NULL,4,3,NULL,'2013-10-19','H.G. Bishop Sarafem','Too young'),
(307,'true',1,4,'Guirgis','2010-10-02',NULL,'H.G. Bishop David'),
(311,NULL,4,NULL,NULL,'2011-05-22','H.G. Bishop Aghathon','Too young'),
(317,NULL,3,3,NULL,'2010-10-02','H.G. Bishop David',NULL),
(320,NULL,4,NULL,NULL,NULL,NULL,'Too young'),
(321,NULL,NULL,NULL,'Michael','2005-05-01','H.G. Bishop Bola',NULL),
(323,NULL,2,NULL,'Michael','1995-05-31','H.G. Bishop Antonious Markos',NULL),
(331,NULL,3,NULL,NULL,'2010-10-02','H.G. Bishop David',NULL),
(338,NULL,2,NULL,'Boktor','2007-11-01','H.G. Bishop Mettaos',NULL),
(339,NULL,2,NULL,NULL,'1995-06-28','H.G. Bishop Abakeer',NULL),
(342,NULL,4,NULL,NULL,NULL,NULL,'Too young'),
(343,NULL,2,NULL,NULL,NULL,NULL,'Add later'),
(344,'false',4,4,NULL,'2013-10-19','H.G. Bishop Sarafem','Too young'),
(348,NULL,2,NULL,NULL,NULL,'H.G. Bishop Pisenti',NULL),
(349,'true',1,NULL,NULL,'2010-10-02','H.G. Bishop David',NULL),
(350,NULL,2,NULL,'George','2013-10-19','H.G. Bishop Sarafem',NULL),
(351,'true',1,NULL,NULL,'1995-05-31','H.G. Bishop Philoppos',NULL),
(352,NULL,3,1,NULL,'2013-10-19','H.G. Bishop Sarafem',NULL),
(353,NULL,3,NULL,NULL,'2011-01-01','H.G. Bishop Theodosius',NULL),
(354,NULL,1,NULL,NULL,'1995-06-10','H.G. Bishop Mettaos','Asked to be excluded'),
(355,NULL,4,8,NULL,'2013-10-19','H.G. Bishop Sarafem','Too young'),
(356,NULL,1,NULL,NULL,'2010-06-25','H.G. Bishop Aghathon','St. Mary - Can\'t do Sunday'),
(357,NULL,1,NULL,'Ibrahim','1995-05-21',NULL,NULL),
(358,NULL,2,NULL,NULL,NULL,NULL,'Asked to be excluded'),
(360,NULL,2,NULL,NULL,NULL,'H.G. Bishop Abakeer',NULL),
(362,NULL,3,1,NULL,'2008-05-17','H.G. Bishop Bola',NULL),
(363,NULL,4,7,NULL,'2013-10-19','H.G. Bishop Sarafem','Too young'),
(364,NULL,4,6,NULL,'2013-10-19','H.G. Bishop Sarafem','Too young'),
(365,NULL,4,2,NULL,'2013-10-19','H.G. Bishop Sarafem','Too young'),
(366,NULL,3,NULL,NULL,'1995-07-04','H.G. Bishop Theodosius',NULL),
(367,NULL,2,NULL,NULL,NULL,NULL,'Add in June'),
(369,NULL,1,NULL,NULL,'1995-05-29','H.G. Bishop Domadius','Asked to be excluded'),
(370,NULL,2,NULL,NULL,'2003-05-17','H.G. Bishop Bola',NULL),
(371,NULL,1,NULL,'Andraous',NULL,NULL,'St. Mary - Can\'t do Sunday'),
(372,NULL,3,NULL,NULL,'2010-07-27','H.G. Bishop David',NULL),
(373,NULL,3,NULL,NULL,NULL,NULL,'Fady to get info'),
(374,NULL,3,NULL,NULL,NULL,NULL,NULL),
(375,NULL,3,NULL,NULL,NULL,NULL,'Fady to get info'),
(376,NULL,2,NULL,NULL,NULL,NULL,NULL),
(377,'true',1,1,'Mikhael','1995-06-28','H.G. Bishop Aghathon',NULL),
(378,NULL,2,NULL,NULL,NULL,NULL,NULL),
(379,NULL,3,2,NULL,'2010-10-02','H.G. Bishop David','Add in April'),
(380,NULL,3,5,NULL,'2010-10-02','H.G. Bishop David',NULL),
(381,NULL,2,1,NULL,NULL,NULL,'Asked to be excluded'),
(382,NULL,3,NULL,NULL,'2010-10-02','H.G. Bishop David',NULL),
(383,NULL,2,2,NULL,'2008-05-17','H.G. Bishop Bola',NULL),
(385,NULL,3,6,NULL,'2010-10-02','H.G. Bishop David',NULL),
(386,NULL,3,6,NULL,'2008-05-17','H.G. Bishop Bola',NULL),
(387,NULL,3,7,NULL,'2008-05-17','H.G. Bishop Bola',NULL),
(388,NULL,2,NULL,NULL,NULL,NULL,'St. Mary - Can\'t commit'),
(389,NULL,2,NULL,NULL,NULL,NULL,'St. Mary - Can\'t commit'),
(390,NULL,2,NULL,NULL,NULL,NULL,'Hani to get info'),
(391,NULL,2,NULL,NULL,NULL,NULL,NULL),
(645,NULL,NULL,NULL,NULL,NULL,NULL,NULL);

INSERT INTO `groupprop_2` (`per_ID`, `c1`, `c2`) VALUES (4,NULL,2),
(151,NULL,NULL),
(293,NULL,NULL),
(301,NULL,1),
(304,NULL,NULL),
(309,NULL,NULL),
(311,NULL,1),
(314,NULL,2),
(319,NULL,NULL),
(328,NULL,NULL),
(344,NULL,1),
(363,NULL,NULL),
(364,NULL,NULL),
(385,NULL,NULL),
(448,NULL,NULL),
(572,NULL,3),
(576,NULL,3),
(617,NULL,NULL),
(618,NULL,1),
(633,NULL,1),
(634,NULL,1),
(635,NULL,NULL),
(636,NULL,NULL),
(637,NULL,NULL),
(639,NULL,1),
(661,NULL,NULL),
(727,NULL,NULL),
(749,NULL,NULL),
(759,NULL,NULL),
(760,NULL,NULL),
(766,NULL,NULL),
(774,NULL,NULL),
(777,NULL,NULL),
(778,NULL,NULL);

INSERT INTO `groupprop_20` (`per_ID`, `c1`) VALUES (5,NULL),
(37,NULL),
(51,NULL),
(94,NULL),
(305,NULL),
(310,NULL),
(312,NULL),
(320,NULL),
(325,NULL),
(342,NULL),
(355,NULL),
(589,NULL),
(602,NULL),
(611,NULL),
(620,NULL),
(621,NULL),
(629,NULL),
(641,NULL),
(649,NULL),
(657,NULL),
(660,NULL),
(761,NULL),
(769,NULL),
(784,NULL),
(789,NULL),
(797,NULL),
(829,NULL),
(855,NULL),
(860,NULL);




INSERT INTO `groupprop_47` (`per_ID`) VALUES (0);


INSERT INTO `groupprop_6` (`per_ID`, `c1`) VALUES (131,NULL),
(326,NULL),
(334,NULL),
(398,NULL),
(590,NULL),
(601,NULL),
(603,NULL),
(607,NULL),
(608,NULL),
(609,NULL),
(612,NULL),
(613,NULL),
(622,NULL),
(652,NULL),
(653,NULL),
(674,NULL),
(675,NULL),
(703,NULL),
(729,NULL),
(754,NULL),
(757,NULL),
(770,NULL),
(773,NULL),
(781,NULL),
(785,NULL),
(788,NULL),
(798,NULL),
(852,NULL),
(862,NULL);

INSERT INTO `groupprop_7` (`per_ID`, `c1`, `c2`) VALUES (39,NULL,NULL),
(42,NULL,NULL),
(104,NULL,NULL),
(134,NULL,NULL),
(216,NULL,NULL),
(300,NULL,1),
(303,NULL,NULL),
(313,NULL,2),
(318,NULL,2),
(327,NULL,1),
(331,NULL,2),
(365,NULL,NULL),
(573,NULL,NULL),
(575,NULL,1),
(577,NULL,1),
(581,NULL,2),
(582,NULL,2),
(662,NULL,NULL),
(663,NULL,NULL),
(664,NULL,1),
(665,NULL,2),
(748,NULL,NULL);

INSERT INTO `groupprop_9` (`per_ID`, `c1`, `c2`) VALUES (47,NULL,NULL),
(170,NULL,NULL),
(190,NULL,NULL),
(285,NULL,NULL),
(296,2,NULL),
(317,1,NULL),
(321,2,NULL),
(329,NULL,NULL),
(330,2,NULL),
(352,2,NULL),
(362,1,NULL),
(373,1,NULL),
(379,1,NULL),
(382,NULL,NULL),
(578,1,NULL),
(579,1,NULL),
(580,NULL,NULL),
(584,1,NULL),
(585,NULL,NULL),
(586,2,NULL),
(669,NULL,NULL);

INSERT INTO `groupprop_master` (`grp_ID`, `prop_ID`, `prop_Field`, `prop_Name`, `prop_Description`, `type_ID`, `prop_Special`, `prop_PersonDisplay`) VALUES (23,1,'c1','Year Joined','',6,NULL,'false');


INSERT INTO `list_lst` (`lst_ID`, `lst_OptionID`, `lst_OptionSequence`, `lst_OptionName`) VALUES (3,5,5,'Scouts'),
(13,1,1,'Teacher'),
(13,2,2,'Student'),
(14,1,1,'Teacher'),
(14,2,2,'Student'),
(15,1,1,'Teacher'),
(15,2,2,'Student'),
(16,1,1,'Teacher'),
(16,2,2,'Student'),
(17,1,1,'Teacher'),
(17,2,2,'Student'),
(18,1,1,'Teacher'),
(18,2,2,'Student'),
(19,1,1,'Member'),
(20,1,1,'Member'),
(21,1,1,'Member'),
(22,1,1,'Member'),
(23,1,1,'Member'),
(24,1,1,'Default Option'),
(24,2,2,'My Custom Item 1'),
(24,3,3,'My Custom Item 2'),
(25,1,1,'Default Option'),
(26,1,1,'Member'),
(27,1,1,'Member'),
(28,1,1,'Member'),
(29,1,1,'Member'),
(30,1,1,'Member'),
(31,1,1,'Member'),
(32,1,1,'Member'),
(33,1,1,'Member'),
(34,1,1,'Member'),
(35,1,1,'Member'),
(36,1,1,'Member'),
(37,1,2,'Member'),
(37,2,1,'Leader');


INSERT INTO `menu_links` (`linkId`, `linkName`, `linkUri`, `linkOrder`) VALUES (1,'ChurchCRM Docs','https://docs.churchcrm.io',0),
(2,'ChurchCRM Website','https://churchcrm.io',0);


INSERT INTO `note_nte` (`nte_ID`, `nte_per_ID`, `nte_fam_ID`, `nte_Private`, `nte_Text`, `nte_DateEntered`, `nte_DateLastEdited`, `nte_EnteredBy`, `nte_EditedBy`, `nte_Type`) VALUES (1,NULL,1,0,'Created','2016-01-01 00:00:00','2009-12-25 07:19:06',1,0,'create'),
(2,2,NULL,0,'Created','2016-01-01 00:00:00','2009-12-25 07:19:06',1,0,'create'),
(3,3,NULL,0,'Created','2016-01-01 00:00:00','2006-05-18 08:07:27',1,0,'create'),
(4,4,NULL,0,'Created','2016-01-01 00:00:00','2016-04-03 09:13:02',1,0,'create'),
(5,5,NULL,0,'Created','2016-01-01 00:00:00','2003-06-23 04:32:34',1,0,'create'),
(6,NULL,2,0,'Created','2016-01-01 00:00:00','2009-04-13 01:17:12',1,0,'create'),
(7,6,NULL,0,'Created','2016-01-01 00:00:00','2009-04-13 01:17:12',1,0,'create'),
(8,7,NULL,0,'Created','2016-01-01 00:00:00','2006-08-18 00:45:56',1,0,'create'),
(9,8,NULL,0,'Created','2016-01-01 00:00:00','2004-11-25 05:24:25',1,0,'create'),
(10,9,NULL,0,'Created','2016-01-01 00:00:00','2009-08-19 12:28:31',1,0,'create'),
(11,10,NULL,0,'Created','2016-01-01 00:00:00','2003-02-22 08:03:31',1,0,'create'),
(12,11,NULL,0,'Created','2016-01-01 00:00:00','2011-12-29 16:42:21',1,0,'create'),
(13,12,NULL,0,'Created','2016-01-01 00:00:00','2014-10-07 16:03:06',1,0,'create'),
(14,13,NULL,0,'Created','2016-01-01 00:00:00','2013-02-28 09:48:03',1,0,'create'),
(15,NULL,3,0,'Created','2016-01-01 00:00:00','2007-11-19 10:08:41',1,0,'create'),
(16,14,NULL,0,'Created','2016-01-01 00:00:00','2007-11-19 10:08:41',1,0,'create'),
(17,15,NULL,0,'Created','2016-01-01 00:00:00','2009-12-31 07:48:03',1,0,'create'),
(18,16,NULL,0,'Created','2016-01-01 00:00:00','2011-05-22 19:11:16',1,0,'create'),
(19,17,NULL,0,'Created','2016-01-01 00:00:00','2003-09-03 15:13:09',1,0,'create'),
(20,NULL,4,0,'Created','2016-01-01 00:00:00','2003-10-14 16:05:17',1,0,'create'),
(21,18,NULL,0,'Created','2016-01-01 00:00:00','2003-10-14 16:05:17',1,0,'create'),
(22,19,NULL,0,'Created','2016-01-01 00:00:00','2008-05-09 05:12:00',1,0,'create'),
(23,20,NULL,0,'Created','2016-01-01 00:00:00','2011-02-18 08:54:47',1,0,'create'),
(24,21,NULL,0,'Created','2016-01-01 00:00:00','2009-08-31 21:41:59',1,0,'create'),
(25,22,NULL,0,'Created','2016-01-01 00:00:00','2007-06-22 01:54:41',1,0,'create'),
(26,23,NULL,0,'Created','2016-01-01 00:00:00','2009-08-13 03:54:14',1,0,'create'),
(27,24,NULL,0,'Created','2016-01-01 00:00:00','2016-03-23 12:51:45',1,0,'create'),
(28,25,NULL,0,'Created','2016-01-01 00:00:00','2007-08-08 06:34:24',1,0,'create'),
(29,NULL,5,0,'Created','2016-01-01 00:00:00','2007-09-14 23:32:06',1,0,'create'),
(30,26,NULL,0,'Created','2016-01-01 00:00:00','2007-09-14 23:32:06',1,0,'create'),
(31,27,NULL,0,'Created','2016-01-01 00:00:00','2004-09-21 04:59:36',1,0,'create'),
(32,NULL,6,0,'Created','2016-01-01 00:00:00','2013-07-25 20:18:03',1,0,'create'),
(33,28,NULL,0,'Created','2016-01-01 00:00:00','2013-07-25 20:18:03',1,0,'create'),
(34,29,NULL,0,'Created','2016-01-01 00:00:00','2004-03-04 00:12:40',1,0,'create'),
(35,30,NULL,0,'Created','2016-01-01 00:00:00','2014-09-29 01:36:32',1,0,'create'),
(36,31,NULL,0,'Created','2016-01-01 00:00:00','2007-04-14 04:13:25',1,0,'create'),
(37,32,NULL,0,'Created','2016-01-01 00:00:00','2010-07-15 12:40:49',1,0,'create'),
(38,33,NULL,0,'Created','2016-01-01 00:00:00','2006-07-25 23:21:13',1,0,'create'),
(39,NULL,7,0,'Created','2016-01-01 00:00:00','2011-08-17 04:00:29',1,0,'create'),
(40,34,NULL,0,'Created','2016-01-01 00:00:00','2011-08-17 04:00:29',1,0,'create'),
(41,35,NULL,0,'Created','2016-01-01 00:00:00','2007-12-26 21:13:22',1,0,'create'),
(43,36,NULL,0,'Created','2016-01-01 00:00:00','2015-02-07 16:23:42',1,0,'create'),
(44,37,NULL,0,'Created','2016-01-01 00:00:00','2005-03-04 15:19:32',1,0,'create'),
(45,38,NULL,0,'Created','2016-01-01 00:00:00','2008-10-02 23:33:21',1,0,'create'),
(46,39,NULL,0,'Created','2016-01-01 00:00:00','2003-04-01 17:32:42',1,0,'create'),
(47,40,NULL,0,'Created','2016-01-01 00:00:00','2015-05-27 00:37:53',1,0,'create'),
(48,41,NULL,0,'Created','2016-01-01 00:00:00','2003-12-11 09:28:32',1,0,'create'),
(49,42,NULL,0,'Created','2016-01-01 00:00:00','2012-03-22 08:26:55',1,0,'create'),
(50,NULL,9,0,'Created','2016-01-01 00:00:00','2013-04-20 15:01:05',1,0,'create'),
(51,43,NULL,0,'Created','2016-01-01 00:00:00','2013-04-20 15:01:05',1,0,'create'),
(52,44,NULL,0,'Created','2016-01-01 00:00:00','2012-02-09 10:41:53',1,0,'create'),
(56,48,NULL,0,'Created','2016-01-01 00:00:00','2010-01-07 01:55:34',1,0,'create'),
(57,49,NULL,0,'Created','2016-01-01 00:00:00','2004-06-21 14:40:43',1,0,'create'),
(58,NULL,10,0,'Created','2016-01-01 00:00:00','2004-09-09 18:40:30',1,0,'create'),
(59,50,NULL,0,'Created','2016-01-01 00:00:00','2004-09-09 18:40:30',1,0,'create'),
(60,51,NULL,0,'Created','2016-01-01 00:00:00','2006-11-20 15:07:23',1,0,'create'),
(61,NULL,11,0,'Created','2016-01-01 00:00:00','2006-10-11 03:51:16',1,0,'create'),
(62,52,NULL,0,'Created','2016-01-01 00:00:00','2006-10-11 03:51:16',1,0,'create'),
(63,53,NULL,0,'Created','2016-01-01 00:00:00','2006-06-21 08:18:13',1,0,'create'),
(64,54,NULL,0,'Created','2016-01-01 00:00:00','2006-05-24 17:02:09',1,0,'create'),
(65,55,NULL,0,'Created','2016-01-01 00:00:00','2015-10-04 01:39:08',1,0,'create'),
(66,56,NULL,0,'Created','2016-01-01 00:00:00','2006-07-23 14:13:59',1,0,'create'),
(67,NULL,12,0,'Created','2016-01-01 00:00:00','2014-08-31 04:21:43',1,0,'create'),
(68,57,NULL,0,'Created','2016-01-01 00:00:00','2014-08-31 04:21:43',1,0,'create'),
(69,58,NULL,0,'Created','2016-01-01 00:00:00','2007-11-22 02:36:13',1,0,'create'),
(70,NULL,13,0,'Created','2016-01-01 00:00:00','2007-02-01 16:50:26',1,0,'create'),
(71,59,NULL,0,'Created','2016-01-01 00:00:00','2007-02-01 16:50:26',1,0,'create'),
(72,60,NULL,0,'Created','2016-01-01 00:00:00','2006-11-07 12:19:08',1,0,'create'),
(73,61,NULL,0,'Created','2016-01-01 00:00:00','2009-03-23 09:24:30',1,0,'create'),
(74,62,NULL,0,'Created','2016-01-01 00:00:00','2013-07-10 17:58:37',1,0,'create'),
(75,63,NULL,0,'Created','2016-01-01 00:00:00','2004-10-13 20:53:29',1,0,'create'),
(79,NULL,14,0,'Created','2016-01-01 00:00:00','2013-10-15 09:25:25',1,0,'create'),
(80,67,NULL,0,'Created','2016-01-01 00:00:00','2013-10-15 09:25:25',1,0,'create'),
(81,68,NULL,0,'Created','2016-01-01 00:00:00','2003-09-29 17:56:26',1,0,'create'),
(82,69,NULL,0,'Created','2016-01-01 00:00:00','2010-10-03 22:37:50',1,0,'create'),
(84,70,NULL,0,'Created','2016-01-01 00:00:00','2003-04-25 18:30:46',1,0,'create'),
(85,71,NULL,0,'Created','2016-01-01 00:00:00','2013-07-20 08:52:02',1,0,'create'),
(86,72,NULL,0,'Created','2016-01-01 00:00:00','2002-10-01 07:06:30',1,0,'create'),
(87,73,NULL,0,'Created','2016-01-01 00:00:00','2006-10-24 06:38:46',1,0,'create'),
(88,74,NULL,0,'Created','2016-01-01 00:00:00','2005-01-21 16:03:19',1,0,'create'),
(89,75,NULL,0,'Created','2016-01-01 00:00:00','2008-02-08 09:12:55',1,0,'create'),
(90,NULL,16,0,'Created','2016-01-01 00:00:00','2016-03-01 14:19:32',1,0,'create'),
(91,76,NULL,0,'Created','2016-01-01 00:00:00','2016-03-01 14:19:32',1,0,'create'),
(92,77,NULL,0,'Created','2016-01-01 00:00:00','2013-07-06 04:09:48',1,0,'create'),
(93,NULL,17,0,'Created','2016-01-01 00:00:00','2014-09-26 00:09:54',1,0,'create'),
(94,78,NULL,0,'Created','2016-01-01 00:00:00','2014-09-26 00:09:54',1,0,'create'),
(95,79,NULL,0,'Created','2016-01-01 00:00:00','2007-06-20 13:29:12',1,0,'create'),
(96,80,NULL,0,'Created','2016-01-01 00:00:00','2015-12-26 15:02:22',1,0,'create'),
(97,81,NULL,0,'Created','2016-01-01 00:00:00','2008-02-28 11:35:15',1,0,'create'),
(98,82,NULL,0,'Created','2016-01-01 00:00:00','2007-04-24 18:10:43',1,0,'create'),
(99,83,NULL,0,'Created','2016-01-01 00:00:00','2011-10-07 17:53:37',1,0,'create'),
(100,NULL,18,0,'Created','2016-01-01 00:00:00','2002-04-09 05:31:36',1,0,'create'),
(101,84,NULL,0,'Created','2016-01-01 00:00:00','2002-04-09 05:31:36',1,0,'create'),
(102,85,NULL,0,'Created','2016-01-01 00:00:00','2015-03-05 07:54:37',1,0,'create'),
(103,86,NULL,0,'Created','2016-01-01 00:00:00','2003-02-10 12:19:20',1,0,'create'),
(104,87,NULL,0,'Created','2016-01-01 00:00:00','2008-11-13 08:27:32',1,0,'create'),
(105,88,NULL,0,'Created','2016-01-01 00:00:00','2008-06-30 07:18:09',1,0,'create'),
(106,89,NULL,0,'Created','2016-01-01 00:00:00','2005-04-12 20:56:36',1,0,'create'),
(107,90,NULL,0,'Created','2016-01-01 00:00:00','2007-01-20 19:02:31',1,0,'create'),
(108,91,NULL,0,'Created','2016-01-01 00:00:00','2010-12-30 01:21:15',1,0,'create'),
(109,NULL,19,0,'Created','2016-01-01 00:00:00','2014-11-23 09:17:25',1,0,'create'),
(110,92,NULL,0,'Created','2016-01-01 00:00:00','2014-11-23 09:17:25',1,0,'create'),
(111,93,NULL,0,'Created','2016-01-01 00:00:00','2011-07-16 02:59:16',1,0,'create'),
(112,94,NULL,0,'Created','2016-01-01 00:00:00','2006-05-25 19:29:47',1,0,'create'),
(113,95,NULL,0,'Created','2016-01-01 00:00:00','2003-07-08 08:25:48',1,0,'create'),
(114,96,NULL,0,'Created','2016-01-01 00:00:00','2006-04-08 10:42:12',1,0,'create'),
(115,97,NULL,0,'Created','2016-01-01 00:00:00','2010-01-28 17:10:25',1,0,'create'),
(116,98,NULL,0,'Created','2016-01-01 00:00:00','2007-02-16 17:31:50',1,0,'create'),
(117,NULL,20,0,'Created','2016-01-01 00:00:00','2014-05-10 06:07:19',1,0,'create'),
(118,99,NULL,0,'Created','2016-01-01 00:00:00','2014-05-10 06:07:19',1,0,'create'),
(119,100,NULL,0,'Created','2016-01-01 00:00:00','2004-09-29 01:37:47',1,0,'create'),
(121,102,NULL,0,'Created','2016-01-01 00:00:00','2005-03-07 21:32:47',1,0,'create'),
(122,103,NULL,0,'Created','2016-01-01 00:00:00','2014-05-16 11:35:23',1,0,'create'),
(123,26,NULL,0,'Updated via Family','2016-11-19 15:23:31',NULL,1,0,'edit'),
(124,27,NULL,0,'Updated via Family','2016-11-19 15:23:31',NULL,1,0,'edit'),
(125,NULL,5,0,'Updated','2016-11-19 15:23:31',NULL,1,0,'edit'),
(126,61,NULL,0,'Updated','2016-11-19 15:25:34',NULL,1,0,'edit'),
(127,62,NULL,0,'Updated','2016-11-19 15:25:41',NULL,1,0,'edit'),
(128,63,NULL,0,'Updated','2016-11-19 15:26:00',NULL,1,0,'edit'),
(129,63,NULL,0,'Updated','2016-11-19 15:27:02',NULL,1,0,'edit'),
(130,60,NULL,0,'Updated','2016-11-19 15:27:13',NULL,1,0,'edit'),
(131,69,NULL,0,'Updated','2016-11-19 15:38:00',NULL,1,0,'edit'),
(132,69,NULL,0,'Profile Image Deleted','2016-11-19 15:38:03',NULL,1,0,'photo'),
(133,68,NULL,0,'Updated','2016-11-19 15:38:31',NULL,1,0,'edit'),
(134,67,NULL,0,'Updated','2016-11-19 15:38:39',NULL,1,0,'edit'),
(135,4,NULL,0,'Updated','2016-11-19 15:39:19',NULL,1,0,'edit'),
(136,5,NULL,0,'Updated','2016-11-19 15:39:30',NULL,1,0,'edit'),
(137,80,NULL,0,'Updated','2016-11-19 15:39:51',NULL,1,0,'edit'),
(138,81,NULL,0,'Updated','2016-11-19 15:39:54',NULL,1,0,'edit'),
(139,82,NULL,0,'Updated','2016-11-19 15:39:58',NULL,1,0,'edit'),
(140,83,NULL,0,'Updated','2016-11-19 15:40:22',NULL,1,0,'edit'),
(141,31,NULL,0,'Updated','2016-11-19 15:40:40',NULL,1,0,'edit'),
(142,33,NULL,0,'Updated','2016-11-19 15:40:43',NULL,1,0,'edit'),
(143,29,NULL,0,'Updated','2016-11-19 15:40:58',NULL,1,0,'edit'),
(144,32,NULL,0,'Updated','2016-11-19 15:41:02',NULL,1,0,'edit'),
(145,30,NULL,0,'Updated','2016-11-19 15:41:11',NULL,1,0,'edit'),
(146,51,NULL,0,'Updated','2016-11-19 15:41:44',NULL,1,0,'edit'),
(147,13,NULL,0,'Updated','2016-11-19 15:42:01',NULL,1,0,'edit'),
(148,12,NULL,0,'Updated','2016-11-19 15:42:04',NULL,1,0,'edit'),
(149,11,NULL,0,'Updated','2016-11-19 15:42:07',NULL,1,0,'edit'),
(150,10,NULL,0,'Updated','2016-11-19 15:42:10',NULL,1,0,'edit'),
(151,9,NULL,0,'Updated','2016-11-19 15:42:14',NULL,1,0,'edit'),
(152,8,NULL,0,'Updated','2016-11-19 15:42:20',NULL,1,0,'edit'),
(153,94,NULL,0,'Updated','2016-11-19 15:42:48',NULL,1,0,'edit'),
(154,95,NULL,0,'Updated','2016-11-19 15:42:57',NULL,1,0,'edit'),
(155,96,NULL,0,'Updated','2016-11-19 15:43:06',NULL,1,0,'edit'),
(156,97,NULL,0,'Updated','2016-11-19 15:43:10',NULL,1,0,'edit'),
(157,53,NULL,0,'Updated','2016-11-19 15:43:22',NULL,1,0,'edit'),
(158,27,NULL,0,'Updated','2016-11-19 15:43:47',NULL,1,0,'edit'),
(159,35,NULL,0,'Updated','2016-11-19 15:44:07',NULL,1,0,'edit'),
(160,35,NULL,0,'Profile Image Deleted','2016-11-19 15:44:11',NULL,1,0,'photo'),
(161,59,NULL,0,'Updated via Family','2016-11-19 15:46:56',NULL,1,0,'edit'),
(162,63,NULL,0,'Updated via Family','2016-11-19 15:46:56',NULL,1,0,'edit'),
(163,60,NULL,0,'Updated via Family','2016-11-19 15:46:56',NULL,1,0,'edit'),
(164,61,NULL,0,'Updated via Family','2016-11-19 15:46:56',NULL,1,0,'edit'),
(165,62,NULL,0,'Updated via Family','2016-11-19 15:46:56',NULL,1,0,'edit'),
(166,NULL,13,0,'Updated','2016-11-19 15:46:56',NULL,1,0,'edit'),
(167,59,NULL,0,'Updated via Family','2016-11-19 15:49:36',NULL,1,0,'edit'),
(168,63,NULL,0,'Updated via Family','2016-11-19 15:49:36',NULL,1,0,'edit'),
(169,60,NULL,0,'Updated via Family','2016-11-19 15:49:36',NULL,1,0,'edit'),
(170,61,NULL,0,'Updated via Family','2016-11-19 15:49:36',NULL,1,0,'edit'),
(171,62,NULL,0,'Updated via Family','2016-11-19 15:49:36',NULL,1,0,'edit'),
(172,NULL,13,0,'Updated','2016-11-19 15:49:36',NULL,1,0,'edit'),
(173,68,NULL,0,'Updated via Family','2016-11-19 15:49:58',NULL,1,0,'edit'),
(174,67,NULL,0,'Updated via Family','2016-11-19 15:49:58',NULL,1,0,'edit'),
(175,69,NULL,0,'Updated via Family','2016-11-19 15:49:58',NULL,1,0,'edit'),
(176,NULL,14,0,'Updated','2016-11-19 15:49:58',NULL,1,0,'edit'),
(177,99,NULL,0,'Updated via Family','2016-11-19 15:50:25',NULL,1,0,'edit'),
(178,100,NULL,0,'Updated via Family','2016-11-19 15:50:25',NULL,1,0,'edit'),
(179,102,NULL,0,'Updated via Family','2016-11-19 15:50:25',NULL,1,0,'edit'),
(180,103,NULL,0,'Updated via Family','2016-11-19 15:50:25',NULL,1,0,'edit'),
(181,NULL,20,0,'Updated','2016-11-19 15:50:25',NULL,1,0,'edit'),
(182,2,NULL,0,'Updated via Family','2016-11-19 15:50:57',NULL,1,0,'edit'),
(183,3,NULL,0,'Updated via Family','2016-11-19 15:50:57',NULL,1,0,'edit'),
(184,4,NULL,0,'Updated via Family','2016-11-19 15:50:57',NULL,1,0,'edit'),
(185,5,NULL,0,'Updated via Family','2016-11-19 15:50:57',NULL,1,0,'edit'),
(186,NULL,1,0,'Updated','2016-11-19 15:50:57',NULL,1,0,'edit'),
(187,78,NULL,0,'Updated via Family','2016-11-19 15:51:35',NULL,1,0,'edit'),
(188,79,NULL,0,'Updated via Family','2016-11-19 15:51:35',NULL,1,0,'edit'),
(189,80,NULL,0,'Updated via Family','2016-11-19 15:51:35',NULL,1,0,'edit'),
(190,81,NULL,0,'Updated via Family','2016-11-19 15:51:35',NULL,1,0,'edit'),
(191,82,NULL,0,'Updated via Family','2016-11-19 15:51:35',NULL,1,0,'edit'),
(192,NULL,17,0,'Updated','2016-11-19 15:51:35',NULL,1,0,'edit'),
(193,43,NULL,0,'Updated via Family','2016-11-19 15:52:17',NULL,1,0,'edit'),
(194,44,NULL,0,'Updated via Family','2016-11-19 15:52:17',NULL,1,0,'edit'),
(195,48,NULL,0,'Updated via Family','2016-11-19 15:52:17',NULL,1,0,'edit'),
(196,49,NULL,0,'Updated via Family','2016-11-19 15:52:17',NULL,1,0,'edit'),
(197,NULL,9,0,'Updated','2016-11-19 15:52:17',NULL,1,0,'edit'),
(198,28,NULL,0,'Updated via Family','2016-11-19 15:52:44',NULL,1,0,'edit'),
(199,30,NULL,0,'Updated via Family','2016-11-19 15:52:44',NULL,1,0,'edit'),
(200,NULL,6,0,'Updated','2016-11-19 15:52:44',NULL,1,0,'edit'),
(201,50,NULL,0,'Updated via Family','2016-11-19 15:52:50',NULL,1,0,'edit'),
(202,NULL,10,0,'Updated','2016-11-19 15:52:50',NULL,1,0,'edit'),
(203,6,NULL,0,'Updated via Family','2016-11-19 15:53:10',NULL,1,0,'edit'),
(204,7,NULL,0,'Updated via Family','2016-11-19 15:53:10',NULL,1,0,'edit'),
(205,8,NULL,0,'Updated via Family','2016-11-19 15:53:10',NULL,1,0,'edit'),
(206,9,NULL,0,'Updated via Family','2016-11-19 15:53:10',NULL,1,0,'edit'),
(207,10,NULL,0,'Updated via Family','2016-11-19 15:53:10',NULL,1,0,'edit'),
(208,11,NULL,0,'Updated via Family','2016-11-19 15:53:10',NULL,1,0,'edit'),
(209,12,NULL,0,'Updated via Family','2016-11-19 15:53:10',NULL,1,0,'edit'),
(210,13,NULL,0,'Updated via Family','2016-11-19 15:53:10',NULL,1,0,'edit'),
(211,NULL,2,0,'Updated','2016-11-19 15:53:10',NULL,1,0,'edit'),
(212,92,NULL,0,'Updated via Family','2016-11-19 15:53:40',NULL,1,0,'edit'),
(213,93,NULL,0,'Updated via Family','2016-11-19 15:53:40',NULL,1,0,'edit'),
(214,98,NULL,0,'Updated via Family','2016-11-19 15:53:40',NULL,1,0,'edit'),
(215,NULL,19,0,'Updated','2016-11-19 15:53:40',NULL,1,0,'edit'),
(216,76,NULL,0,'Updated via Family','2016-11-19 15:53:48',NULL,1,0,'edit'),
(217,77,NULL,0,'Updated via Family','2016-11-19 15:53:48',NULL,1,0,'edit'),
(218,NULL,16,0,'Updated','2016-11-19 15:53:48',NULL,1,0,'edit'),
(219,14,NULL,0,'Updated via Family','2016-11-19 15:54:09',NULL,1,0,'edit'),
(220,15,NULL,0,'Updated via Family','2016-11-19 15:54:09',NULL,1,0,'edit'),
(221,16,NULL,0,'Updated via Family','2016-11-19 15:54:09',NULL,1,0,'edit'),
(222,17,NULL,0,'Updated via Family','2016-11-19 15:54:09',NULL,1,0,'edit'),
(223,NULL,3,0,'Updated','2016-11-19 15:54:09',NULL,1,0,'edit'),
(224,52,NULL,0,'Updated via Family','2016-11-19 15:54:22',NULL,1,0,'edit'),
(225,54,NULL,0,'Updated via Family','2016-11-19 15:54:22',NULL,1,0,'edit'),
(226,55,NULL,0,'Updated via Family','2016-11-19 15:54:22',NULL,1,0,'edit'),
(227,56,NULL,0,'Updated via Family','2016-11-19 15:54:22',NULL,1,0,'edit'),
(228,NULL,11,0,'Updated','2016-11-19 15:54:22',NULL,1,0,'edit'),
(229,57,NULL,0,'Updated via Family','2016-11-19 15:54:30',NULL,1,0,'edit'),
(230,58,NULL,0,'Updated via Family','2016-11-19 15:54:30',NULL,1,0,'edit'),
(231,NULL,12,0,'Updated','2016-11-19 15:54:30',NULL,1,0,'edit'),
(232,18,NULL,0,'Updated via Family','2016-11-19 15:55:11',NULL,1,0,'edit'),
(233,19,NULL,0,'Updated via Family','2016-11-19 15:55:11',NULL,1,0,'edit'),
(234,20,NULL,0,'Updated via Family','2016-11-19 15:55:11',NULL,1,0,'edit'),
(235,21,NULL,0,'Updated via Family','2016-11-19 15:55:11',NULL,1,0,'edit'),
(236,22,NULL,0,'Updated via Family','2016-11-19 15:55:11',NULL,1,0,'edit'),
(237,23,NULL,0,'Updated via Family','2016-11-19 15:55:11',NULL,1,0,'edit'),
(238,24,NULL,0,'Updated via Family','2016-11-19 15:55:11',NULL,1,0,'edit'),
(239,25,NULL,0,'Updated via Family','2016-11-19 15:55:11',NULL,1,0,'edit'),
(240,NULL,4,0,'Updated','2016-11-19 15:55:11',NULL,1,0,'edit'),
(241,84,NULL,0,'Updated via Family','2016-11-19 15:56:04',NULL,1,0,'edit'),
(242,85,NULL,0,'Updated via Family','2016-11-19 15:56:04',NULL,1,0,'edit'),
(243,86,NULL,0,'Updated via Family','2016-11-19 15:56:04',NULL,1,0,'edit'),
(244,87,NULL,0,'Updated via Family','2016-11-19 15:56:04',NULL,1,0,'edit'),
(245,88,NULL,0,'Updated via Family','2016-11-19 15:56:04',NULL,1,0,'edit'),
(246,89,NULL,0,'Updated via Family','2016-11-19 15:56:04',NULL,1,0,'edit'),
(247,90,NULL,0,'Updated via Family','2016-11-19 15:56:04',NULL,1,0,'edit'),
(248,91,NULL,0,'Updated via Family','2016-11-19 15:56:04',NULL,1,0,'edit'),
(249,NULL,18,0,'Updated','2016-11-19 15:56:04',NULL,1,0,'edit'),
(250,26,NULL,0,'Updated via Family','2016-11-19 15:56:49',NULL,1,0,'edit'),
(251,NULL,5,0,'Updated','2016-11-19 15:56:49',NULL,1,0,'edit'),
(252,34,NULL,0,'Updated via Family','2016-11-19 15:56:55',NULL,1,0,'edit'),
(253,NULL,7,0,'Updated','2016-11-19 15:56:55',NULL,1,0,'edit'),
(254,3,NULL,0,'Updated','2016-11-19 16:07:39',NULL,1,0,'edit'),
(255,84,NULL,0,'Updated via Family','2016-11-19 16:42:37',NULL,1,0,'edit'),
(256,85,NULL,0,'Updated via Family','2016-11-19 16:42:37',NULL,1,0,'edit'),
(257,87,NULL,0,'Updated via Family','2016-11-19 16:42:37',NULL,1,0,'edit'),
(258,88,NULL,0,'Updated via Family','2016-11-19 16:42:37',NULL,1,0,'edit'),
(259,89,NULL,0,'Updated via Family','2016-11-19 16:42:37',NULL,1,0,'edit'),
(260,90,NULL,0,'Updated via Family','2016-11-19 16:42:37',NULL,1,0,'edit'),
(261,91,NULL,0,'Updated via Family','2016-11-19 16:42:37',NULL,1,0,'edit'),
(262,86,NULL,0,'Updated via Family','2016-11-19 16:42:37',NULL,1,0,'edit'),
(263,NULL,18,0,'Updated','2016-11-19 16:42:37',NULL,1,0,'edit'),
(264,84,NULL,0,'Updated via Family','2016-11-19 16:43:48',NULL,1,0,'edit'),
(265,85,NULL,0,'Updated via Family','2016-11-19 16:43:48',NULL,1,0,'edit'),
(266,87,NULL,0,'Updated via Family','2016-11-19 16:43:48',NULL,1,0,'edit'),
(267,88,NULL,0,'Updated via Family','2016-11-19 16:43:48',NULL,1,0,'edit'),
(268,89,NULL,0,'Updated via Family','2016-11-19 16:43:48',NULL,1,0,'edit'),
(269,90,NULL,0,'Updated via Family','2016-11-19 16:43:48',NULL,1,0,'edit'),
(270,91,NULL,0,'Updated via Family','2016-11-19 16:43:48',NULL,1,0,'edit'),
(271,86,NULL,0,'Updated via Family','2016-11-19 16:43:48',NULL,1,0,'edit'),
(272,NULL,18,0,'Updated','2016-11-19 16:43:48',NULL,1,0,'edit'),
(273,NULL,21,0,'Created','0000-00-00 00:00:00','2017-04-15 17:19:26',-1,0,'create'),
(274,104,NULL,0,'Created','2017-04-15 17:20:21',NULL,-1,0,'create'),
(275,105,NULL,0,'Created','2017-04-15 17:20:21',NULL,-1,0,'create'),
(276,106,NULL,0,'Created','2017-04-15 17:20:21',NULL,-1,0,'create'),
(277,107,NULL,0,'Created','2017-04-15 17:20:21',NULL,-1,0,'create'),
(278,14,NULL,0,'Updated via Family','2017-04-15 17:21:40',NULL,1,0,'edit'),
(279,15,NULL,0,'Updated via Family','2017-04-15 17:21:40',NULL,1,0,'edit'),
(280,16,NULL,0,'Updated via Family','2017-04-15 17:21:40',NULL,1,0,'edit'),
(281,17,NULL,0,'Updated via Family','2017-04-15 17:21:40',NULL,1,0,'edit'),
(282,NULL,3,0,'Updated','2017-04-15 17:21:40',NULL,1,0,'edit'),
(283,26,NULL,0,'Updated via Family','2017-04-15 17:22:04',NULL,1,0,'edit'),
(284,NULL,5,0,'Updated','2017-04-15 17:22:04',NULL,1,0,'edit'),
(285,50,NULL,0,'Updated via Family','2017-04-15 17:22:19',NULL,1,0,'edit'),
(286,NULL,10,0,'Updated','2017-04-15 17:22:19',NULL,1,0,'edit'),
(287,NULL,4,0,'Updated','0000-00-00 00:00:00','2016-11-19 15:55:11',1,0,'edit'),
(288,NULL,4,0,'Deactivated the Family','2017-04-15 17:34:50',NULL,1,0,'edit'),
(289,3,NULL,0,'system user password reset','2017-12-18 00:43:09',NULL,1,0,'user'),
(290,3,NULL,0,'system user password changed by admin','2017-12-18 00:43:33',NULL,1,0,'user'),
(291,3,NULL,0,'system user password reset','2017-12-18 00:45:44',NULL,1,0,'user'),
(292,3,NULL,0,'system user password reset','2017-12-18 00:47:43',NULL,1,0,'user'),
(293,96,NULL,0,'Deleted from group: ','2017-12-23 14:46:01',NULL,1,0,'group'),
(294,96,NULL,0,'Deleted from group: Class 4-5','2017-12-23 14:46:59',NULL,1,0,'group'),
(295,96,NULL,0,'Added to group: High School Class','2017-12-23 14:48:34',NULL,1,0,'group'),
(296,3,NULL,0,'system user password changed by admin','2017-12-23 16:49:29',NULL,1,0,'user'),
(297,35,NULL,0,'Updated','2018-01-01 19:25:55',NULL,1,0,'edit'),
(298,1,NULL,0,NULL,'2018-02-19 17:11:42',NULL,1,0,'user'),
(299,26,NULL,0,'Added to group: Clergy','2019-09-08 21:23:06',NULL,1,0,'group'),
(300,2,NULL,0,'Added to group: Clergy','2019-09-08 21:23:18',NULL,1,0,'group'),
(301,78,NULL,0,'Updated','2019-09-08 21:43:50',NULL,3,0,'edit'),
(302,80,NULL,0,'Updated','2019-09-08 21:44:06',NULL,3,0,'edit'),
(303,50,NULL,0,'Updated via Family','2019-09-11 23:04:11',NULL,1,0,'edit'),
(304,NULL,10,0,'Updated','2019-09-11 23:04:11',NULL,1,0,'edit'),
(305,50,NULL,0,'Updated','2019-09-11 23:09:35',NULL,1,0,'edit'),
(306,95,NULL,0,'system user login reset','2020-11-27 11:40:54',NULL,1,0,'user'),
(307,95,NULL,0,'system user password reset','2020-11-27 11:40:56',NULL,1,0,'user'),
(308,NULL,2,0,'Verification email sent','2020-11-27 11:43:34',NULL,1,0,'verify-link'),
(309,3,NULL,0,NULL,'2020-11-27 11:45:28',NULL,1,0,'user'),
(310,105,NULL,0,'Updated','2021-03-21 17:45:34',NULL,1,0,'edit'),
(311,105,NULL,0,'Updated','2021-03-21 17:46:45',NULL,1,0,'edit'),
(312,104,NULL,0,'Updated','2021-04-25 09:41:33',NULL,1,0,'edit'),
(313,104,NULL,0,'Updated via Family','2021-04-25 09:45:44',NULL,1,0,'edit'),
(314,105,NULL,0,'Updated via Family','2021-04-25 09:45:44',NULL,1,0,'edit'),
(315,106,NULL,0,'Updated via Family','2021-04-25 09:45:44',NULL,1,0,'edit'),
(316,107,NULL,0,'Updated via Family','2021-04-25 09:45:44',NULL,1,0,'edit'),
(317,NULL,21,0,'Updated','2021-04-25 09:45:44',NULL,1,0,'edit'),
(318,95,NULL,0,'system user login reset','2021-04-25 10:04:41',NULL,1,0,'user'),
(319,95,NULL,0,'system user password reset','2021-04-25 10:04:43',NULL,1,0,'user'),
(320,NULL,2,0,'Verification email sent','2021-04-25 10:04:53',NULL,3,0,'verify-link'),
(321,76,NULL,0,'system user password changed by admin','2021-04-25 10:10:53',NULL,1,0,'user'),
(322,NULL,3,0,'Updated','2017-04-15 17:21:40',NULL,1,0,'edit'),
(323,NULL,3,0,'Deactivated the Family','2021-04-25 10:21:17',NULL,3,0,'edit'),
(324,NULL,3,0,'Updated','2017-04-15 17:21:40',NULL,1,0,'edit'),
(325,NULL,3,0,'Activated the Family','2021-04-25 10:21:56',NULL,3,0,'edit'),
(333,114,NULL,0,'Created','2021-04-25 10:32:31',NULL,3,0,'create'),
(334,3,NULL,0,'system user changed password','2021-04-25 10:36:28',NULL,3,0,'user'),
(335,3,NULL,0,'system user changed password','2021-04-25 10:37:04',NULL,3,0,'user'),
(336,95,NULL,0,'system user login reset','2021-04-25 10:39:46',NULL,1,0,'user'),
(337,95,NULL,0,'system user password reset','2021-04-25 10:39:49',NULL,1,0,'user'),
(338,NULL,2,0,'Verification email sent','2021-04-25 10:39:55',NULL,3,0,'verify-link'),
(339,95,NULL,0,'system user login reset','2021-04-25 10:41:32',NULL,1,0,'user'),
(340,95,NULL,0,'system user password reset','2021-04-25 10:41:35',NULL,1,0,'user'),
(341,NULL,2,0,'Verification email sent','2021-04-25 10:41:41',NULL,3,0,'verify-link'),
(342,76,NULL,0,'system user password changed by admin','2021-04-25 10:47:42',NULL,1,0,'user'),
(343,NULL,23,0,'Created','2021-04-25 10:50:11',NULL,-1,0,'create'),
(344,115,NULL,0,'Created','2021-04-25 10:50:12',NULL,-1,0,'create'),
(345,116,NULL,0,'Created','2021-04-25 10:50:12',NULL,-1,0,'create'),
(346,NULL,3,0,'Updated','2017-04-15 17:21:40',NULL,1,0,'edit'),
(347,NULL,3,0,'Deactivated the Family','2021-04-25 10:53:35',NULL,3,0,'edit'),
(355,123,NULL,0,'Created','2021-04-25 10:56:50',NULL,3,0,'create'),
(356,3,NULL,0,'system user changed password','2021-04-25 10:58:36',NULL,3,0,'user'),
(357,3,NULL,0,'system user changed password','2021-04-25 10:58:53',NULL,3,0,'user'),
(365,NULL,6,0,'Updated','2016-11-19 15:52:44',NULL,1,0,'edit'),
(366,NULL,6,0,'Deactivated the Family','2021-04-25 12:37:28',NULL,1,0,'edit'),
(367,NULL,6,0,'Updated','2016-11-19 15:52:44',NULL,1,0,'edit'),
(368,NULL,6,0,'Activated the Family','2021-04-25 12:38:17',NULL,1,0,'edit'),
(376,NULL,3,0,'Updated','2017-04-15 17:21:40',NULL,1,0,'edit'),
(377,NULL,3,0,'Activated the Family','2021-04-25 12:43:11',NULL,3,0,'edit'),
(378,NULL,3,0,'Updated','2017-04-15 17:21:40',NULL,1,0,'edit'),
(379,NULL,3,0,'Deactivated the Family','2021-04-25 12:44:14',NULL,3,0,'edit'),
(380,NULL,3,0,'Updated','2017-04-15 17:21:40',NULL,1,0,'edit'),
(381,NULL,3,0,'Activated the Family','2021-04-25 12:44:28',NULL,3,0,'edit'),
(389,NULL,3,0,'Updated','2017-04-15 17:21:40',NULL,1,0,'edit'),
(390,NULL,3,0,'Deactivated the Family','2021-04-25 12:46:20',NULL,3,0,'edit'),
(391,NULL,3,0,'Updated','2017-04-15 17:21:40',NULL,1,0,'edit'),
(392,NULL,3,0,'Activated the Family','2021-04-25 12:47:01',NULL,3,0,'edit'),
(393,NULL,3,0,'Updated','2017-04-15 17:21:40',NULL,1,0,'edit'),
(394,NULL,3,0,'Deactivated the Family','2021-04-25 12:47:11',NULL,3,0,'edit'),
(395,NULL,3,0,'Updated','2017-04-15 17:21:40',NULL,1,0,'edit'),
(396,NULL,3,0,'Activated the Family','2021-04-25 12:47:22',NULL,3,0,'edit'),
(404,NULL,3,0,'Updated','2017-04-15 17:21:40',NULL,1,0,'edit'),
(405,NULL,3,0,'Deactivated the Family','2021-04-25 12:48:01',NULL,3,0,'edit'),
(406,NULL,3,0,'Updated','2017-04-15 17:21:40',NULL,1,0,'edit'),
(407,NULL,3,0,'Activated the Family','2021-04-25 12:48:12',NULL,3,0,'edit'),
(415,95,NULL,0,'system user login reset','2021-04-25 13:09:08',NULL,1,0,'user'),
(416,95,NULL,0,'system user password reset','2021-04-25 13:09:10',NULL,1,0,'user'),
(417,NULL,2,0,'Verification email sent','2021-04-25 13:09:15',NULL,3,0,'verify-link'),
(418,76,NULL,0,'system user password changed by admin','2021-04-25 13:11:31',NULL,1,0,'user'),
(422,NULL,3,0,'Updated','2017-04-15 17:21:40',NULL,1,0,'edit'),
(423,NULL,3,0,'Deactivated the Family','2021-04-25 13:15:16',NULL,3,0,'edit'),
(424,NULL,3,0,'Updated','2017-04-15 17:21:40',NULL,1,0,'edit'),
(425,NULL,3,0,'Activated the Family','2021-04-25 13:15:29',NULL,3,0,'edit'),
(433,162,NULL,0,'Created','2021-04-25 13:17:35',NULL,3,0,'create'),
(434,3,NULL,0,'system user changed password','2021-04-25 13:18:40',NULL,3,0,'user'),
(435,3,NULL,0,'system user changed password','2021-04-25 13:18:50',NULL,3,0,'user'),
(436,95,NULL,0,'system user login reset','2021-04-25 16:15:58',NULL,1,0,'user'),
(437,95,NULL,0,'system user password reset','2021-04-25 16:16:00',NULL,1,0,'user'),
(438,NULL,2,0,'Verification email sent','2021-04-25 16:16:06',NULL,3,0,'verify-link'),
(439,76,NULL,0,'system user password changed by admin','2021-04-25 16:18:39',NULL,1,0,'user'),
(440,NULL,3,0,'Updated','2017-04-15 17:21:40',NULL,1,0,'edit'),
(441,NULL,3,0,'Deactivated the Family','2021-04-25 16:23:48',NULL,3,0,'edit'),
(442,NULL,3,0,'Updated','2017-04-15 17:21:40',NULL,1,0,'edit'),
(443,NULL,3,0,'Activated the Family','2021-04-25 16:24:03',NULL,3,0,'edit'),
(451,169,NULL,0,'Created','2021-04-25 16:26:33',NULL,3,0,'create'),
(452,3,NULL,0,'system user changed password','2021-04-25 16:27:52',NULL,3,0,'user'),
(453,3,NULL,0,'system user changed password','2021-04-25 16:28:03',NULL,3,0,'user'),
(454,95,NULL,0,'system user login reset','2021-04-25 16:39:21',NULL,1,0,'user'),
(455,95,NULL,0,'system user password reset','2021-04-25 16:39:23',NULL,1,0,'user'),
(456,NULL,2,0,'Verification email sent','2021-04-25 16:39:28',NULL,3,0,'verify-link'),
(457,76,NULL,0,'system user password changed by admin','2021-04-25 16:42:01',NULL,1,0,'user'),
(458,95,NULL,0,'system user login reset','2021-04-25 16:46:55',NULL,1,0,'user'),
(459,95,NULL,0,'system user password reset','2021-04-25 16:46:56',NULL,1,0,'user'),
(460,NULL,2,0,'Verification email sent','2021-04-25 16:47:02',NULL,3,0,'verify-link'),
(461,95,NULL,0,'system user login reset','2021-04-25 16:48:44',NULL,1,0,'user'),
(462,95,NULL,0,'system user password reset','2021-04-25 16:48:47',NULL,1,0,'user'),
(463,NULL,2,0,'Verification email sent','2021-04-25 16:48:54',NULL,3,0,'verify-link'),
(464,76,NULL,0,'system user password changed by admin','2021-04-25 16:53:24',NULL,1,0,'user'),
(468,NULL,3,0,'Updated','2017-04-15 17:21:40',NULL,1,0,'edit'),
(469,NULL,3,0,'Deactivated the Family','2021-04-25 16:57:34',NULL,3,0,'edit'),
(470,NULL,3,0,'Updated','2017-04-15 17:21:40',NULL,1,0,'edit'),
(471,NULL,3,0,'Activated the Family','2021-04-25 16:57:51',NULL,3,0,'edit'),
(479,178,NULL,0,'Created','2021-04-25 16:59:38',NULL,3,0,'create'),
(480,3,NULL,0,'system user changed password','2021-04-25 17:00:41',NULL,3,0,'user'),
(481,3,NULL,0,'system user changed password','2021-04-25 17:00:51',NULL,3,0,'user'),
(482,95,NULL,0,'system user login reset','2021-04-25 17:04:32',NULL,1,0,'user'),
(483,95,NULL,0,'system user password reset','2021-04-25 17:04:34',NULL,1,0,'user'),
(484,NULL,2,0,'Verification email sent','2021-04-25 17:04:39',NULL,3,0,'verify-link'),
(485,76,NULL,0,'system user password changed by admin','2021-04-25 17:06:53',NULL,1,0,'user'),
(486,95,NULL,0,'system user login reset','2021-04-25 17:18:54',NULL,1,0,'user'),
(487,95,NULL,0,'system user password reset','2021-04-25 17:18:56',NULL,1,0,'user'),
(488,NULL,2,0,'Verification email sent','2021-04-25 17:19:01',NULL,3,0,'verify-link'),
(489,76,NULL,0,'system user password changed by admin','2021-04-25 17:21:52',NULL,1,0,'user'),
(493,NULL,3,0,'Updated','2017-04-15 17:21:40',NULL,1,0,'edit'),
(494,NULL,3,0,'Deactivated the Family','2021-04-25 17:28:05',NULL,3,0,'edit'),
(495,NULL,3,0,'Updated','2017-04-15 17:21:40',NULL,1,0,'edit'),
(496,NULL,3,0,'Activated the Family','2021-04-25 17:28:47',NULL,3,0,'edit'),
(504,187,NULL,0,'Created','2021-04-25 17:30:35',NULL,3,0,'create'),
(505,3,NULL,0,'system user changed password','2021-04-25 17:31:49',NULL,3,0,'user'),
(506,3,NULL,0,'system user changed password','2021-04-25 17:32:01',NULL,3,0,'user'),
(507,95,NULL,0,'system user login reset','2021-04-25 17:34:18',NULL,1,0,'user'),
(508,95,NULL,0,'system user password reset','2021-04-25 17:34:21',NULL,1,0,'user'),
(509,NULL,2,0,'Verification email sent','2021-04-25 17:34:27',NULL,3,0,'verify-link'),
(510,76,NULL,0,'system user password changed by admin','2021-04-25 17:36:33',NULL,1,0,'user'),
(514,NULL,3,0,'Updated','2017-04-15 17:21:40',NULL,1,0,'edit'),
(515,NULL,3,0,'Deactivated the Family','2021-04-25 17:38:50',NULL,3,0,'edit'),
(516,NULL,3,0,'Updated','2017-04-15 17:21:40',NULL,1,0,'edit'),
(517,NULL,3,0,'Activated the Family','2021-04-25 17:39:02',NULL,3,0,'edit'),
(525,196,NULL,0,'Created','2021-04-25 17:40:34',NULL,3,0,'create'),
(526,3,NULL,0,'system user changed password','2021-04-25 17:41:28',NULL,3,0,'user'),
(527,3,NULL,0,'system user changed password','2021-04-25 17:41:37',NULL,3,0,'user'),
(528,95,NULL,0,'system user login reset','2021-04-25 20:00:09',NULL,1,0,'user'),
(529,95,NULL,0,'system user password reset','2021-04-25 20:00:11',NULL,1,0,'user'),
(530,NULL,2,0,'Verification email sent','2021-04-25 20:00:18',NULL,3,0,'verify-link'),
(531,76,NULL,0,'system user password changed by admin','2021-04-25 20:03:06',NULL,1,0,'user'),
(535,NULL,3,0,'Updated','2017-04-15 17:21:40',NULL,1,0,'edit'),
(536,NULL,3,0,'Deactivated the Family','2021-04-25 20:07:22',NULL,3,0,'edit'),
(537,NULL,3,0,'Updated','2017-04-15 17:21:40',NULL,1,0,'edit'),
(538,NULL,3,0,'Activated the Family','2021-04-25 20:07:35',NULL,3,0,'edit'),
(546,205,NULL,0,'Created','2021-04-25 20:09:02',NULL,3,0,'create'),
(547,3,NULL,0,'system user changed password','2021-04-25 20:09:55',NULL,3,0,'user'),
(548,3,NULL,0,'system user changed password','2021-04-25 20:10:04',NULL,3,0,'user'),
(549,95,NULL,0,'system user login reset','2021-04-25 21:32:18',NULL,1,0,'user'),
(550,95,NULL,0,'system user password reset','2021-04-25 21:32:21',NULL,1,0,'user'),
(551,NULL,2,0,'Verification email sent','2021-04-25 21:32:26',NULL,3,0,'verify-link'),
(552,76,NULL,0,'system user password changed by admin','2021-04-25 21:35:47',NULL,1,0,'user'),
(553,19,NULL,0,'Updated','2021-04-25 21:36:05',NULL,1,0,'edit'),
(554,18,NULL,0,'Updated via Family','2021-04-25 21:36:43',NULL,1,0,'edit'),
(555,19,NULL,0,'Updated via Family','2021-04-25 21:36:43',NULL,1,0,'edit'),
(556,21,NULL,0,'Updated via Family','2021-04-25 21:36:43',NULL,1,0,'edit'),
(557,22,NULL,0,'Updated via Family','2021-04-25 21:36:43',NULL,1,0,'edit'),
(558,23,NULL,0,'Updated via Family','2021-04-25 21:36:43',NULL,1,0,'edit'),
(559,24,NULL,0,'Updated via Family','2021-04-25 21:36:43',NULL,1,0,'edit'),
(560,25,NULL,0,'Updated via Family','2021-04-25 21:36:43',NULL,1,0,'edit'),
(561,20,NULL,0,'Updated via Family','2021-04-25 21:36:43',NULL,1,0,'edit'),
(562,NULL,4,0,'Updated','2021-04-25 21:36:43',NULL,1,0,'edit'),
(563,NULL,3,0,'Updated','2017-04-15 17:21:40',NULL,1,0,'edit'),
(564,NULL,3,0,'Deactivated the Family','2021-04-25 21:40:39',NULL,3,0,'edit'),
(565,NULL,3,0,'Updated','2017-04-15 17:21:40',NULL,1,0,'edit'),
(566,NULL,3,0,'Activated the Family','2021-04-25 21:40:56',NULL,3,0,'edit'),
(574,212,NULL,0,'Created','2021-04-25 21:43:48',NULL,3,0,'create'),
(575,3,NULL,0,'system user changed password','2021-04-25 21:45:00',NULL,3,0,'user'),
(576,3,NULL,0,'system user changed password','2021-04-25 21:45:10',NULL,3,0,'user'),
(577,95,NULL,0,'system user login reset','2021-04-25 21:48:47',NULL,1,0,'user'),
(578,95,NULL,0,'system user password reset','2021-04-25 21:48:49',NULL,1,0,'user'),
(579,NULL,2,0,'Verification email sent','2021-04-25 21:48:55',NULL,3,0,'verify-link'),
(580,76,NULL,0,'system user password changed by admin','2021-04-25 21:51:42',NULL,1,0,'user'),
(581,NULL,42,0,'Created','2021-04-25 21:52:35',NULL,-1,0,'create'),
(582,213,NULL,0,'Created','2021-04-25 21:52:35',NULL,-1,0,'create'),
(583,214,NULL,0,'Created','2021-04-25 21:52:35',NULL,-1,0,'create'),
(584,NULL,3,0,'Updated','2017-04-15 17:21:40',NULL,1,0,'edit'),
(585,NULL,3,0,'Deactivated the Family','2021-04-25 21:54:26',NULL,3,0,'edit'),
(586,NULL,3,0,'Updated','2017-04-15 17:21:40',NULL,1,0,'edit'),
(587,NULL,3,0,'Activated the Family','2021-04-25 21:54:47',NULL,3,0,'edit'),
(595,221,NULL,0,'Created','2021-04-25 21:57:16',NULL,3,0,'create'),
(596,3,NULL,0,'system user changed password','2021-04-25 21:58:46',NULL,3,0,'user'),
(597,3,NULL,0,'system user changed password','2021-04-25 21:58:58',NULL,3,0,'user'),
(598,95,NULL,0,'system user login reset','2021-04-25 22:39:43',NULL,1,0,'user'),
(599,95,NULL,0,'system user password reset','2021-04-25 22:39:46',NULL,1,0,'user'),
(600,NULL,2,0,'Verification email sent','2021-04-25 22:39:53',NULL,3,0,'verify-link'),
(601,76,NULL,0,'system user password changed by admin','2021-04-25 22:42:54',NULL,1,0,'user'),
(602,NULL,3,0,'Updated','2017-04-15 17:21:40',NULL,1,0,'edit'),
(603,NULL,3,0,'Deactivated the Family','2021-04-25 22:48:03',NULL,3,0,'edit'),
(604,NULL,3,0,'Updated','2017-04-15 17:21:40',NULL,1,0,'edit'),
(605,NULL,3,0,'Activated the Family','2021-04-25 22:48:22',NULL,3,0,'edit'),
(613,228,NULL,0,'Created','2021-04-25 22:50:53',NULL,3,0,'create'),
(614,3,NULL,0,'system user changed password','2021-04-25 22:52:22',NULL,3,0,'user'),
(615,3,NULL,0,'system user changed password','2021-04-25 22:52:34',NULL,3,0,'user'),
(616,NULL,13,0,'Updated','2016-11-19 15:49:36',NULL,1,0,'edit'),
(617,NULL,13,0,'Deactivated the Family','2022-12-03 14:38:02',NULL,1,0,'edit'),
(618,NULL,13,0,'Updated','2016-11-19 15:49:36',NULL,1,0,'edit'),
(619,NULL,13,0,'Activated the Family','2022-12-03 14:38:26',NULL,1,0,'edit'),
(620,95,NULL,0,'system user deleted','2022-12-03 17:05:27',NULL,1,0,'user'),
(621,76,NULL,0,'system user deleted','2022-12-03 17:06:34',NULL,1,0,'user'),
(622,3,NULL,0,'system user deleted','2022-12-03 17:07:19',NULL,1,0,'user'),
(623,59,NULL,0,'system user created','2022-12-03 17:09:58',NULL,1,0,'user'),
(624,59,NULL,0,'system user deleted','2022-12-03 17:10:05',NULL,1,0,'user'),
(625,59,NULL,0,'system user created','2022-12-03 17:12:15',NULL,1,0,'user'),
(626,59,NULL,0,'system user deleted','2022-12-03 17:12:22',NULL,1,0,'user'),
(627,3,NULL,0,'system user created','2022-12-29 18:40:16',NULL,1,0,'user'),
(628,3,NULL,0,NULL,'2022-12-29 18:40:27',NULL,1,0,'user'),
(629,3,NULL,0,'system user password changed by admin','2022-12-29 18:43:18',NULL,1,0,'user'),
(630,95,NULL,0,'system user created','2022-12-29 21:01:30',NULL,1,0,'user'),
(631,95,NULL,0,'system user login reset','2022-12-29 21:01:40',NULL,1,0,'user'),
(632,95,NULL,0,'system user password reset','2022-12-29 21:01:42',NULL,1,0,'user'),
(633,88,NULL,0,'Updated','2023-11-16 12:39:33',NULL,1,0,'edit'),
(635,95,NULL,0,'system user password changed by admin','2025-12-01 19:32:56',NULL,1,0,'user'),
(636,95,NULL,0,'system user updated','2025-12-01 19:33:14',NULL,1,0,'user'),
(637,99,NULL,0,'system user created','2025-12-01 20:26:05',NULL,1,0,'user'),
(638,99,NULL,0,'system user created','2025-12-01 20:26:05',NULL,1,0,'user'),
(639,5,NULL,0,'<p>Public note: Albert volunteers with the parking ministry on Sundays.</p>','2016-01-01 00:00:00','2016-01-01 00:00:00',1,0,'note'),
(640,5,NULL,1,'<p>Private note (admin): Albert requested confidential pastoral follow-up.</p>','2016-01-01 00:00:00','2016-01-01 00:00:00',1,0,'note'),
(641,6,NULL,1,'<p>Private note (Notes user): Constance is going through a family hardship &ndash; keep discreet.</p>','2016-01-01 00:00:00','2016-01-01 00:00:00',3,0,'note'),
(642,6,NULL,0,'<p>Public note: Constance joined the choir this month.</p>','2016-01-01 00:00:00','2016-01-01 00:00:00',3,0,'note'),
(643,9,NULL,1,'<p>Private note (admin): Jean has a safety concern on file &ndash; do not share address.</p>','2016-01-01 00:00:00','2016-01-01 00:00:00',1,0,'note'),
(644,10,NULL,0,'<p>Public note: Tom completed the newcomers class.</p>','2016-01-01 00:00:00','2016-01-01 00:00:00',1,0,'note'),
(645,NULL,3,0,'<p>Public note: The Lewis family hosts the monthly potluck.</p>','2016-01-01 00:00:00','2016-01-01 00:00:00',1,0,'note'),
(646,NULL,3,1,'<p>Private note (admin): Lewis family requested financial-assistance confidentiality.</p>','2016-01-01 00:00:00','2016-01-01 00:00:00',1,0,'note'),
(647,NULL,4,1,'<p>Private note (Notes user): Ray family going through a custody matter &ndash; keep discreet.</p>','2016-01-01 00:00:00','2016-01-01 00:00:00',3,0,'note'),
(648,NULL,4,0,'<p>Public note: Ray family new members as of this quarter.</p>','2016-01-01 00:00:00','2016-01-01 00:00:00',3,0,'note'),
(649,NULL,5,1,'<p>Private note (admin): Smith family has a safety flag &ndash; do not publish contact info.</p>','2016-01-01 00:00:00','2016-01-01 00:00:00',1,0,'note'),
(650,NULL,6,0,'<p>Public note: Dixon family volunteers for the greeting team.</p>','2016-01-01 00:00:00','2016-01-01 00:00:00',1,0,'note');


INSERT INTO `person2group2role_p2g2r` (`p2g2r_per_ID`, `p2g2r_grp_ID`, `p2g2r_rle_ID`) VALUES (2,9,1),
(2,11,1),
(4,1,1),
(5,1,2),
(7,6,1),
(8,1,2),
(9,1,2),
(10,2,2),
(11,3,2),
(12,5,2),
(13,2,2),
(16,5,2),
(21,6,2),
(22,4,2),
(24,4,2),
(25,5,2),
(26,7,1),
(26,11,1),
(30,3,2),
(60,7,1),
(63,1,1),
(63,8,1),
(67,2,1),
(79,5,1),
(79,9,1),
(80,2,2),
(80,8,1),
(82,2,2),
(83,9,1),
(93,6,1),
(95,8,1),
(96,5,2),
(100,4,1);


INSERT INTO `person_custom` (`per_ID`, `c1`, `c2`, `c3`, `c4`) VALUES (19,NULL,NULL,NULL,NULL),
(50,NULL,NULL,'Law School',NULL),
(78,2,NULL,NULL,NULL),
(80,NULL,'Fr. Join Smith',NULL,NULL),
(88,NULL,NULL,NULL,NULL),
(104,NULL,NULL,NULL,2),
(105,NULL,NULL,NULL,NULL),
(114,NULL,NULL,NULL,NULL),
(123,NULL,NULL,NULL,NULL),
(162,NULL,NULL,NULL,NULL),
(169,NULL,NULL,NULL,NULL),
(178,NULL,NULL,NULL,NULL),
(187,NULL,NULL,NULL,NULL),
(196,NULL,NULL,NULL,NULL),
(205,NULL,NULL,NULL,NULL),
(212,NULL,NULL,NULL,NULL),
(221,NULL,NULL,NULL,NULL),
(228,NULL,NULL,NULL,NULL);

INSERT INTO `person_custom_master` (`custom_Order`, `custom_Field`, `custom_Name`, `custom_Special`, `custom_FieldSec`, `type_ID`) VALUES (1,'c1','Father of confession',11,2,9),
(2,'c2','Father of confession - Other',NULL,2,3),
(3,'c3','Highest Degree Received',NULL,1,4),
(4,'c4','My Custom Drop Down List',24,1,12);

INSERT INTO `person_custom_master` (`custom_Order`, `custom_Field`, `custom_Name`, `custom_Special`, `custom_FieldSec`, `type_ID`) VALUES
(5,'c5','Giving Review Note',NULL,8,4),
(6,'c6','Tithe Start Date',NULL,8,2),
(7,'c7','Pastoral Care Notes',NULL,9,5),
(8,'c8','Baptism Year',NULL,1,6),
(9,'c9','Background Check Cleared',NULL,7,1),
(10,'c10','Preferred Season',NULL,4,7),
(11,'c11','Household Size',NULL,5,8),
(12,'c12','Annual Pledge Amount',NULL,8,10),
(13,'c13','Backup Phone',NULL,3,11);
INSERT INTO `person_custom` (`per_ID`, `c2`, `c5`, `c6`, `c7`, `c8`, `c9`, `c10`, `c11`, `c12`, `c13`) VALUES
(2,'Spiritual director note','Pledge reviewed 2026','2024-01-07','Hospital visit scheduled; keep confidential.',2009,'true','fall',4,1250.00,'(555) 010-1313')
ON DUPLICATE KEY UPDATE `c2`=VALUES(`c2`), `c5`=VALUES(`c5`), `c6`=VALUES(`c6`), `c7`=VALUES(`c7`), `c8`=VALUES(`c8`), `c9`=VALUES(`c9`), `c10`=VALUES(`c10`), `c11`=VALUES(`c11`), `c12`=VALUES(`c12`), `c13`=VALUES(`c13`);

-- Angels class students (group 1) with custom values for the class list PDF. c3 and c8 are open to
-- everyone, c5 needs Finance, c7 needs Notes. Person 9 keeps every field empty.
INSERT INTO `person_custom` (`per_ID`, `c3`, `c5`, `c7`, `c8`) VALUES
(5,'Peanut allergy','Scholarship reviewed','Meets weekly with the pastor.',2018),
(8,'Asthma inhaler in backpack',NULL,NULL,NULL)
ON DUPLICATE KEY UPDATE `c3`=VALUES(`c3`), `c5`=VALUES(`c5`), `c7`=VALUES(`c7`), `c8`=VALUES(`c8`);

-- Sunday School students (#12101) carry per_grd_ID = age on 1 Sept 2026, the start of the school year; option ID = age (US names, list 6). Students 19+ have no grade option and stay NULL, so the empty state stays covered.
INSERT INTO `person_per` (`per_ID`, `per_Title`, `per_FirstName`, `per_MiddleName`, `per_LastName`, `per_Suffix`, `per_Address1`, `per_Address2`, `per_City`, `per_State`, `per_Zip`, `per_Country`, `per_HomePhone`, `per_WorkPhone`, `per_CellPhone`, `per_Email`, `per_WorkEmail`, `per_BirthMonth`, `per_BirthDay`, `per_BirthYear`, `per_MembershipDate`, `per_DateDeceased`, `per_Gender`, `per_fmr_ID`, `per_cls_ID`, `per_fam_ID`, `per_Envelope`, `per_DateLastEdited`, `per_DateEntered`, `per_EnteredBy`, `per_EditedBy`, `per_FriendDate`, `per_Flags`, `per_Facebook`, `per_Twitter`, `per_LinkedIn`, `per_DateDeactivated`, `per_NeedsReview`, `per_grd_ID`) VALUES (2,'Mr','Mathew','','Campbell','','3259 Daisy Dr','','Denton','AR','','USA','(728)-139-0768','','(003)-025-4087','mathew.campbell@example.com',NULL,6,15,1970,NULL,NULL,1,1,1,1,NULL,NULL,'2009-12-25 07:19:06',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(3,'Mr','Tony','','Campbell','','9889 Lone Wolf Trail','','Worcester','ME','','USA','(221) 294-5282','','(820) 203-5704','tony.wade@example.com','',3,3,1945,NULL,NULL,1,0,2,NULL,0,'2016-11-19 16:07:39','2006-05-18 08:07:27',1,1,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(4,'Mr','Darren','','Campbell','','8142 Locust Rd','','Tucson','WV','','USA','(336) 819-5290','','(800) 502-3720','darren.freeman@example.com','',7,23,1910,NULL,NULL,1,4,5,1,0,'2016-11-19 15:39:19','2016-04-03 09:13:02',1,1,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(5,'Mr','Albert','','Campbell','','2560 Edwards Rd','','Garland','MT','','USA','(389) 860-7800','','(591) 749-3007','albert.garcia@example.com','',9,9,2013,NULL,NULL,1,3,1,1,0,'2016-11-19 15:39:30','2003-06-23 04:32:34',1,1,NULL,0,NULL,NULL,NULL,NULL,0,12),
(6,'Mrs','Constance','','Hart','','4878 Valley View Ln','','Grand Rapids','ND','','USA','(042)-989-4488','','(385)-141-5437','constance.hart@example.com',NULL,7,8,1966,NULL,NULL,2,1,1,2,NULL,NULL,'2009-04-13 01:17:12',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(7,'Mr','Marion','','Hart','','9211 Railroad St','','Rockford','ME','','USA','(178)-657-2640','','(167)-162-6079','marion.sutton@example.com',NULL,11,11,1960,NULL,NULL,1,2,1,2,NULL,NULL,'2006-08-18 00:45:56',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(8,'Ms','Herminia','','Hart','','9302 Mcclellan Rd','','Anna','AR','','USA','(628) 153-9939','','(568) 461-7599','herminia.bennett@example.com','',11,1,2016,NULL,NULL,2,3,1,2,0,'2016-11-19 15:42:20','2004-11-25 05:24:25',1,1,NULL,0,NULL,NULL,NULL,NULL,0,9),
(9,'Mrs','Jean','','Hart','','1952 E Sandy Lake Rd','','Grand Prairie','VA','','USA','(079) 999-6246','','(604) 581-1182','jean.williams@example.com','',6,7,2015,NULL,NULL,2,3,1,2,0,'2016-11-19 15:42:14','2009-08-19 12:28:31',1,1,NULL,0,NULL,NULL,NULL,NULL,0,11),
(10,'Mr','Tom','','Hart','','3822 Ranchview Dr','','Yakima','MT','','USA','(527) 157-1824','','(295) 083-9014','tom.gardner@example.com','',6,29,2014,NULL,NULL,1,3,1,2,0,'2016-11-19 15:42:10','2003-02-22 08:03:31',1,1,NULL,0,NULL,NULL,NULL,NULL,0,12),
(11,'Miss','Isabella','','Hart','','1062 W Campbell Ave','','Orange','AZ','','USA','(812) 239-4176','','(370) 444-2204','isabella.murphy@example.com','',11,1,2013,NULL,NULL,2,3,1,2,0,'2016-11-19 15:42:07','2011-12-29 16:42:21',1,1,NULL,0,NULL,NULL,NULL,NULL,0,12),
(12,'Miss','Hannah','','Hart','','8339 W Campbell Ave','','Cincinnati','MA','','USA','(807) 426-5975','','(438) 063-5382','hannah.dean@example.com','',11,10,2012,NULL,NULL,2,3,1,2,0,'2016-11-19 15:42:04','2014-10-07 16:03:06',1,1,NULL,0,NULL,NULL,NULL,NULL,0,13),
(13,'Mr','Ivan','','Hart','','9113 Wheeler Ridge Dr','','Glendale','FL','','USA','(087) 032-9002','','(722) 034-5627','ivan.hayes@example.com','',2,8,2010,NULL,NULL,1,3,1,2,0,'2016-11-19 15:42:01','2013-02-28 09:48:03',1,1,NULL,0,NULL,NULL,NULL,NULL,0,16),
(14,'Mr','Nathan','','Lewis','','2379 Northaven Rd','','Detroit','WV','','USA','(609)-441-0871','','(289)-209-6037','nathan.lewis@example.com',NULL,9,5,1947,NULL,NULL,1,1,1,3,NULL,NULL,'2007-11-19 10:08:41',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(15,'Miss','Vivan','','Lewis','','4179 Nowlin Rd','','Burkburnett','CO','','USA','(705)-700-7379','','(673)-131-2063','vivan.stone@example.com',NULL,1,7,1953,NULL,NULL,2,2,2,3,NULL,NULL,'2009-12-31 07:48:03',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(16,'Miss','Alicia','','Lewis','','9671 Crockett St','','Antioch','AK','','USA','(207)-652-5270','','(101)-986-5384','alicia.wood@example.com',NULL,5,8,2001,NULL,NULL,2,3,2,3,NULL,NULL,'2011-05-22 19:11:16',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(17,'Mr','Edwin','','Lewis','','8088 Westheimer Rd','','New Haven','OK','','USA','(282)-503-9925','','(564)-714-4633','edwin.adams@example.com',NULL,4,3,1960,NULL,NULL,1,4,5,3,NULL,NULL,'2003-09-03 15:13:09',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(18,'Miss','Kathryn','','Ray','','4212 Parker Rd','','Chesapeake','WI','','USA','(220)-345-1335','','(698)-371-0398','kathryn.ray@example.com',NULL,1,1,1961,NULL,NULL,2,1,1,4,NULL,NULL,'2003-10-14 16:05:17',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(19,'Ms','Laurie','','Ray','','8886 Edwards Rd','','Burkburnett','OK','','USA','(729) 498-1504','','(325) 373-6885','laurie.spencer@example.com','',4,0,1945,NULL,'2019-04-12',2,2,1,4,0,'2021-04-25 21:36:05','2008-05-09 05:12:00',1,1,NULL,0,'','','',NULL,0,NULL),
(20,'Mr','Ruben','','Ray','','4029 Marsh Ln','','Laredo','PA','','USA','(025)-226-8939','','(860)-989-5496','ruben.robertson@example.com',NULL,7,31,1947,NULL,NULL,1,4,2,4,NULL,NULL,'2011-02-18 08:54:47',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(21,'Mr','Anthony','','Ray','','1384 Mockingbird Hill','','Hartford','TX','','USA','(338)-134-5037','','(824)-719-7975','anthony.romero@example.com',NULL,8,11,2001,NULL,NULL,1,3,2,4,NULL,NULL,'2009-08-31 21:41:59',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(22,'Ms','Tiffany','','Ray','','5628 College St','','Houston','WI','','USA','(345)-423-2511','','(290)-521-0022','tiffany.mitchelle@example.com',NULL,9,11,2003,NULL,NULL,2,3,2,4,NULL,NULL,'2007-06-22 01:54:41',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(23,'Miss','Leah','','Ray','','3962 Preston Rd','','Seattle','IN','','USA','(062)-298-8987','','(460)-918-7940','leah.romero@example.com',NULL,2,28,2008,NULL,NULL,2,3,2,4,NULL,NULL,'2009-08-13 03:54:14',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(24,'Mr','Clyde','','Ray','','6667 Elgin St','','Flint','ID','','USA','(033)-156-6960','','(880)-267-2598','clyde.prescott@example.com',NULL,8,11,2007,NULL,NULL,1,3,2,4,NULL,NULL,'2016-03-23 12:51:45',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(25,'Mrs','Peyton','','Ray','','2168 Daisy Dr','','Ontario','CT','','USA','(872)-942-4541','','(575)-806-0327','peyton.caldwell@example.com',NULL,12,18,2005,NULL,NULL,2,3,2,4,NULL,NULL,'2007-08-08 06:34:24',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(26,'Mr','Paul','','Smith','','5572 Robinson Rd','','Santa Clarita','KY','','USA','(886)-863-1106','','(619)-224-1159','paul.robertson@example.com',NULL,11,21,1983,NULL,NULL,1,1,1,5,NULL,NULL,'2007-09-14 23:32:06',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(27,'Mr','Isaac','','Murry','','4358 W Pecan St','','Columbus','IN','','USA','(094) 366-3908','','(776) 335-5061','isaac.medina@example.com','',7,18,1967,NULL,NULL,1,0,0,NULL,0,'2016-11-19 15:43:47','2004-09-21 04:59:36',1,1,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(28,'Mr','Rafael','','Dixon','','6730 Mockingbird Hill','','Roanoke','IL','','USA','(449)-349-7865','','(868)-958-9892','rafael.dixon@example.com',NULL,12,4,1990,NULL,NULL,1,1,2,6,NULL,NULL,'2013-07-25 20:18:03',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(29,'Mr','Flenn','','Dixon','','1240 Preston Rd','','Cary','MS','','USA','(003) 336-4322','','(053) 745-5201','flenn.watts@example.com','',10,28,1959,NULL,NULL,1,0,0,NULL,0,'2016-11-19 15:40:58','2004-03-04 00:12:40',1,1,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(30,'Miss','Kenzi','','Dixon','','8077 Mcclellan Rd','','Lancaster','PA','','USA','(644) 129-3577','','(930) 426-1283','kenzi.fields@example.com','',4,30,2012,NULL,NULL,2,3,2,6,0,'2016-11-19 15:41:11','2014-09-29 01:36:32',1,1,NULL,0,NULL,NULL,NULL,NULL,0,14),
(31,'Miss','Paula','','Dixon','','5240 Brown Terrace','','Orange','TN','','USA','(306) 612-2729','','(669) 399-3249','paula.rice@example.com','',9,10,1973,NULL,NULL,2,0,0,NULL,0,'2016-11-19 15:40:40','2007-04-14 04:13:25',1,1,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(32,'Mr','Chad','','Dixon','','3902 Robinson Rd','','Fort Worth','AZ','','USA','(933) 231-0313','','(525) 406-0888','chad.fuller@example.com','',2,20,1992,NULL,NULL,1,0,0,NULL,0,'2016-11-19 15:41:02','2010-07-15 12:40:49',1,1,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(33,'Ms','Riley','','Dixon','','2739 E Sandy Lake Rd','','Frederick','AZ','','USA','(601) 891-3110','','(283) 918-7088','riley.reed@example.com','',9,23,1961,NULL,NULL,2,0,0,NULL,0,'2016-11-19 15:40:43','2006-07-25 23:21:13',1,1,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(34,'Mr','Alvin','','Stewart','','7045 Wycliff Ave','','Gainesville','SD','','USA','(813)-837-2427','','(919)-556-7534','alvin.stewart@example.com',NULL,12,16,1974,NULL,NULL,1,1,1,7,NULL,NULL,'2011-08-17 04:00:29',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(35,'Mr','Shane','','Stewart','','9986 Blossom Hill Rd','','Hayward','KY','','USA','(988) 219-6753','','(271) 473-8298','tony.wade@example.com','',1,16,1951,NULL,NULL,1,0,0,NULL,0,'2018-01-01 19:25:55','2007-12-26 21:13:22',1,1,NULL,0,NULL,'','',NULL,0,NULL),
(36,'Miss','Kathryn',NULL,'Robertson',NULL,'7218 E Pecan St',NULL,'Gilbert','NE',NULL,'USA','(109)-946-0677',NULL,'(493)-248-4574','kathryn.robertson@example.com',NULL,1,14,1977,NULL,NULL,2,1,0,NULL,NULL,NULL,'2015-02-07 16:23:42',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(37,'Mr','Wayne',NULL,'Robertson',NULL,'5100 Bollinger Rd',NULL,'Bridgeport','WV',NULL,'USA','(584)-942-4752',NULL,'(947)-378-9079','wayne.jacobs@example.com',NULL,3,10,1982,NULL,NULL,1,2,0,NULL,NULL,NULL,'2005-03-04 15:19:32',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(38,'Miss','Mae',NULL,'Robertson',NULL,'5205 Saddle Dr',NULL,'Fort Wayne','PA',NULL,'USA','(572)-934-2319',NULL,'(625)-704-9068','mae.robinson@example.com',NULL,8,19,1979,NULL,NULL,2,3,0,NULL,NULL,NULL,'2008-10-02 23:33:21',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(39,'Mr','Soham',NULL,'Robertson',NULL,'3619 Daisy Dr',NULL,'San Jose','AL',NULL,'USA','(789)-386-8063',NULL,'(314)-889-8596','soham.vargas@example.com',NULL,10,3,1961,NULL,NULL,1,3,0,NULL,NULL,NULL,'2003-04-01 17:32:42',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(40,'Mr','Austin',NULL,'Robertson',NULL,'5722 Adams St',NULL,'Rochester','NJ',NULL,'USA','(728)-300-2942',NULL,'(359)-620-0341','austin.chapman@example.com',NULL,7,13,1977,NULL,NULL,1,3,0,NULL,NULL,NULL,'2015-05-27 00:37:53',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(41,'Mrs','Stella',NULL,'Robertson',NULL,'5862 Brown Terrace',NULL,'Centennial','AK',NULL,'USA','(751)-040-3371',NULL,'(979)-231-1273','stella.steward@example.com',NULL,2,15,1956,NULL,NULL,2,3,0,NULL,NULL,NULL,'2003-12-11 09:28:32',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(42,'Mr','Clinton',NULL,'Robertson',NULL,'1916 Lone Wolf Trail',NULL,'Glendale','OR',NULL,'USA','(253)-317-5937',NULL,'(954)-007-6834','clinton.black@example.com',NULL,10,20,1969,NULL,NULL,1,3,0,NULL,NULL,NULL,'2012-03-22 08:26:55',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(43,'Ms','Natalie','','Diaz','','1158 Harrison Ct','','Hialeah','IA','','USA','(613)-399-6088','','(129)-829-3141','natalie.diaz@example.com',NULL,5,26,1970,NULL,NULL,2,1,3,9,NULL,NULL,'2013-04-20 15:01:05',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(44,'Mrs','Rhonda','','Diaz','','7320 Cackson St','','Murrieta','NH','','USA','(169)-598-1721','','(839)-859-9851','rhonda.mcdonalid@example.com',NULL,4,4,1973,NULL,NULL,2,2,3,9,NULL,NULL,'2012-02-09 10:41:53',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(48,'Mr','Kurt','','Diaz','','5324 Adams St','','Richardson','WI','','USA','(284)-936-1476','','(220)-137-4630','kurt.hernandez@example.com',NULL,6,20,2005,NULL,NULL,1,3,3,9,NULL,NULL,'2010-01-07 01:55:34',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(49,'Ms','Lorraine','','Diaz','','4771 Crockett St','','Las Cruces','MA','','USA','(344)-896-8256','','(825)-077-7472','lorraine.craig@example.com',NULL,7,26,2007,NULL,NULL,2,3,3,9,NULL,NULL,'2004-06-21 14:40:43',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(50,'Mrs','Sherri','','Gordon','','1255 Brown Terrace','','Louisville','MI','','USA','(215) 006-0420','','(730) 313-8457','sherri.gordon@example.com','',12,18,1972,NULL,NULL,2,1,2,10,0,'2019-09-11 23:09:35','2004-09-09 18:40:30',1,1,NULL,0,NULL,'','',NULL,0,NULL),
(51,'Ms','Rebecca','','Gordon','','6049 Lone Wolf Trail','','Fayetteville','VA','','USA','(808) 292-7083','','(134) 378-9433','rebecca.walker@example.com','',11,28,1960,NULL,NULL,2,0,0,NULL,0,'2016-11-19 15:41:44','2006-11-20 15:07:23',1,1,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(52,'Mr','Vernon','','Newman','','5427 Stevens Creek Blvd','','Orlando','MN','','USA','(792)-676-7007','','(427)-110-3793','vernon.newman@example.com',NULL,8,24,1961,NULL,NULL,1,1,0,11,NULL,NULL,'2006-10-11 03:51:16',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(53,'Mr','George','','Newman','','9425 Lovers Ln','','Madison','LA','','USA','(321) 940-9019','','(782) 311-7625','george.powell@example.com','',5,5,1988,NULL,NULL,1,0,0,NULL,0,'2016-11-19 15:43:22','2006-06-21 08:18:13',1,1,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(54,'Mr','Connor','','Newman','','7304 Parker Rd','','Forney','CA','','USA','(838)-504-2399','','(354)-932-3933','connor.silva@example.com',NULL,5,12,1977,NULL,NULL,1,3,0,11,NULL,NULL,'2006-05-24 17:02:09',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(55,'Mrs','Marie','','Newman','','3717 Lovers Ln','','Hialeah','NE','','USA','(833)-140-7523','','(740)-971-1815','marie.king@example.com',NULL,10,20,1950,NULL,'2021-08-30',2,4,0,11,NULL,NULL,'2015-10-04 01:39:08',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(56,'Mr','Norman','','Newman','','8751 E North St','','Norwalk','TX','','USA','(185)-313-3302','','(936)-644-4251','norman.rice@example.com',NULL,3,9,1970,NULL,NULL,1,4,0,11,NULL,NULL,'2006-07-23 14:13:59',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(57,'Mr','Jon','','Olson','','1272 Shady Ln Dr','','Toledo','MT','','USA','(698)-235-3995','','(242)-098-1494','jon.olson@example.com',NULL,1,20,1981,NULL,NULL,1,1,1,12,NULL,NULL,'2014-08-31 04:21:43',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(58,'Ms','Sandra','','Olson','','6590 Ranchview Dr','','Mcallen','RI','','USA','(071)-579-9864','','(654)-049-3879','sandra.vasquez@example.com',NULL,12,28,1992,NULL,NULL,2,2,1,12,NULL,NULL,'2007-11-22 02:36:13',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(59,'Mr','Franklin','','Beck','','6381 Valwood Pkwy','','Buffalo','ME','','USA','(237)-926-6342','','(742)-524-0575','franklin.beck@example.com',NULL,7,30,1974,NULL,NULL,1,1,0,13,NULL,NULL,'2007-02-01 16:50:26',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(60,'Mr','Joel','','Beck','','2334 Daisy Dr','','Yakima','UT','','USA','(206) 919-0303','','(748) 409-3185','joel.murray@example.com','',6,26,2011,NULL,NULL,1,3,0,13,0,'2016-11-19 15:27:13','2006-11-07 12:19:08',1,1,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(61,'Miss','Stella','','Beck','','9568 Mockingbird Hill','','Inglewood','IL','','USA','(830) 356-0875','','(970) 626-0902','stella.soto@example.com','',7,18,2010,NULL,NULL,2,3,0,13,0,'2016-11-19 15:25:34','2009-03-23 09:24:30',1,1,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(62,'Ms','Emma','','Beck','','8890 Hunters Creek Dr','','Vallejo','MT','','USA','(623) 770-5283','','(447) 069-6505','emma.rice@example.com','',11,30,2015,NULL,NULL,2,3,0,13,0,'2016-11-19 15:25:41','2013-07-10 17:58:37',1,1,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(63,'Miss','Julie','','Beck','','9648 Frances Ct','','Amarillo','OK','','USA','(523) 696-1294','','(107) 329-0388','julie.gregory@example.com','',8,21,1982,NULL,NULL,2,2,0,13,0,'2016-11-19 15:27:02','2004-10-13 20:53:29',1,1,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(67,'Miss','Brianna','','Berry','','1931 Edwards Rd','','Riverside','PA','','USA','(174) 272-0341','','(310) 207-4173','brianna.berry@example.com','',10,17,1977,NULL,NULL,2,2,1,14,0,'2016-11-19 15:38:39','2013-10-15 09:25:25',1,1,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(68,'Mr','Salvador','','Berry','','1487 W Sherman Dr','','Portland','NJ','','USA','(004) 784-0725','','(696) 118-7224','salvador.robertson@example.com','',11,9,1944,NULL,'2023-02-17',1,1,1,14,0,'2016-11-19 15:38:31','2003-09-29 17:56:26',1,1,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(69,'Mr','Salvador','','Berry','','7928 Country Club Rd','','Lincoln','FL','','USA','(873) 186-8043','','(063) 874-1910','salvador.steward@example.com','',11,1,2011,NULL,NULL,1,3,1,14,0,'2016-11-19 15:38:00','2010-10-03 22:37:50',1,1,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(70,'Ms','Edith',NULL,'Simmons',NULL,'3395 N Stelling Rd',NULL,'Murrieta','KY',NULL,'USA','(228)-690-1613',NULL,'(602)-815-9891','edith.simmons@example.com',NULL,3,25,1977,NULL,NULL,2,1,0,NULL,NULL,NULL,'2003-04-25 18:30:46',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(71,'Mr','Dave',NULL,'Simmons',NULL,'7581 Central St',NULL,'Roseville','RI',NULL,'USA','(196)-952-9025',NULL,'(850)-773-0796','dave.bradley@example.com',NULL,2,17,1965,NULL,NULL,1,2,0,NULL,NULL,NULL,'2013-07-20 08:52:02',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(72,'Mr','Jonathan',NULL,'Simmons',NULL,'4096 Elgin St',NULL,'Saint Paul','OR',NULL,'USA','(267)-764-5383',NULL,'(359)-187-3057','jonathan.holland@example.com',NULL,3,10,1983,NULL,NULL,1,3,0,NULL,NULL,NULL,'2002-10-01 07:06:30',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(73,'Mr','Allen',NULL,'Simmons',NULL,'5097 Sunset St',NULL,'Belen','CO',NULL,'USA','(084)-776-1439',NULL,'(549)-426-1692','allen.howard@example.com',NULL,12,18,1983,NULL,NULL,1,3,0,NULL,NULL,NULL,'2006-10-24 06:38:46',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(74,'Mr','Micheal',NULL,'Simmons',NULL,'9703 Harrison Ct',NULL,'Alexandria','MD',NULL,'USA','(025)-038-3863',NULL,'(542)-730-3571','micheal.gordon@example.com',NULL,7,27,1987,NULL,NULL,1,3,0,NULL,NULL,NULL,'2005-01-21 16:03:19',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(75,'Mr','Kelly',NULL,'Simmons',NULL,'7765 Marsh Ln',NULL,'Oxnard','UT',NULL,'USA','(637)-815-9511',NULL,'(747)-456-7524','kelly.foster@example.com',NULL,12,9,1960,NULL,NULL,1,3,0,NULL,NULL,NULL,'2008-02-08 09:12:55',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(76,'Mr','Leroy','','Larson','','3866 Edwards Rd','','Inglewood','CO','','USA','(663)-858-8880','','(731)-811-2661','leroy.larson@example.com',NULL,3,17,1993,NULL,NULL,1,1,2,16,NULL,NULL,'2016-03-01 14:19:32',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(77,'Ms','Natalie','','Larson','','5739 Hunters Creek Dr','','Charleston','NM','','USA','(209)-144-2421','','(265)-630-7859','natalie.lynch@example.com',NULL,5,23,1977,NULL,NULL,2,2,2,16,NULL,NULL,'2013-07-06 04:09:48',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(78,'Mr','Norman','','Cooper','','1782 Daisy Dr','','Oxnard','GA','','USA','(718) 878-3276','','(912) 550-0265','norman.cooper@example.com','',2,15,1967,NULL,NULL,1,1,1,17,NULL,'2019-09-08 21:43:50','2014-09-26 00:09:54',1,3,NULL,0,NULL,'','',NULL,0,NULL),
(79,'Mr','Bradley','','Cooper','','9496 Cackson St','','El Monte','ME','','USA','(020)-152-0784','','(129)-121-8642','bradley.spencer@example.com',NULL,10,28,1990,NULL,NULL,1,2,5,17,NULL,NULL,'2007-06-20 13:29:12',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(80,'Miss','Judy','','Cooper','','5515 Lakeshore Rd','','Forney','AZ','','USA','(538) 341-4356','','(784) 554-0404','judy.douglas@example.com','',1,3,2010,NULL,NULL,2,3,1,17,0,'2019-09-08 21:44:06','2015-12-26 15:02:22',1,3,NULL,0,NULL,'','',NULL,0,16),
(81,'Mrs','Isobel','','Cooper','','9849 Fairview St','','Edgewood','MD','','USA','(375) 417-6951','','(086) 565-1921','isobel.jimenez@example.com','',11,5,2012,NULL,NULL,2,3,1,17,0,'2016-11-19 15:39:54','2008-02-28 11:35:15',1,1,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(82,'Mr','Jesse','','Cooper','','4450 Brown Terrace','','Aurora','FL','','USA','(036) 874-8797','','(725) 279-2801','jesse.morales@example.com','',2,20,2014,NULL,NULL,1,3,1,17,0,'2016-11-19 15:39:58','2007-04-24 18:10:43',1,1,NULL,0,NULL,NULL,NULL,NULL,0,12),
(83,'Ms','Terry','','Cooper','','6299 Daisy Dr','','St. Louis','CT','','USA','(948) 039-8020','','(800) 640-6871','terry.kim@example.com','',9,20,1982,NULL,NULL,2,0,0,NULL,0,'2016-11-19 15:40:22','2011-10-07 17:53:37',1,1,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(84,'Mr','Randall','','Riley','','1403 Avondale Ave','','Scottsdale','ID','','USA','(055)-343-0760','','(217)-027-5703','randall.riley@example.com',NULL,9,10,1982,NULL,NULL,1,1,1,18,NULL,NULL,'2002-04-09 05:31:36',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(85,'Mr','Bernard','','Riley','','6129 Mockingbird Ln','','Portland','SC','','USA','(753)-827-4801','','(367)-872-9300','bernard.shaw@example.com',NULL,5,31,1988,NULL,NULL,1,2,1,18,NULL,NULL,'2015-03-05 07:54:37',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(86,'Ms','Charlene','','Riley','','2764 Mcgowen St','','Van Alstyne','ME','','USA','(351)-644-7769','','(272)-375-0289','charlene.holmes@example.com',NULL,2,24,1994,NULL,NULL,2,4,2,18,NULL,NULL,'2003-02-10 12:19:20',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(87,'Mr','Scott','','Riley','','6514 Lovers Ln','','Greeley','SC','','USA','(225)-752-3695','','(811)-926-7831','scott.curtis@example.com',NULL,9,12,2011,NULL,NULL,1,3,2,18,NULL,NULL,'2008-11-13 08:27:32',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(88,'Mr','Cecil','','Riley','','3843 Locust Rd','','Modesto','MS','','USA','(195) 545-9986','','(997) 692-8061','cecil.brooks@example.com','',12,29,NULL,NULL,NULL,1,3,2,18,0,'2023-11-16 12:39:33','2008-06-30 07:18:09',1,1,NULL,0,'','','',NULL,0,NULL),
(89,'Mr','Charlie','','Riley','','7456 Walnut Hill Ln','','Berkeley','AR','','USA','(683)-044-6359','','(243)-373-2589','charlie.steward@example.com',NULL,11,28,2013,NULL,NULL,1,3,2,18,NULL,NULL,'2005-04-12 20:56:36',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(90,'Mr','Tomothy','','Riley','','1151 First Street','','Santa Ana','KS','','USA','(428)-265-4577','','(314)-894-6418','tomothy.morris@example.com',NULL,5,20,2015,NULL,NULL,1,3,2,18,NULL,NULL,'2007-01-20 19:02:31',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(91,'Mrs','Lydia','','Riley','','5887 Daisy Dr','','Sacramento','MS','','USA','(979)-417-1072','','(082)-882-0459','lydia.beck@example.com',NULL,10,18,2016,NULL,NULL,2,3,2,18,NULL,NULL,'2010-12-30 01:21:15',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(92,'Mr','Bruce','','Kennedy','','9481 Wycliff Ave','','Long Beach','KY','','USA','(306)-408-4342','','(414)-142-2127','bruce.kennedy@example.com',NULL,3,14,1968,NULL,NULL,1,1,1,19,NULL,NULL,'2014-11-23 09:17:25',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(93,'Ms','Katie','','Kennedy','','8164 W Sherman Dr','','Miramar','MA','','USA','(130)-036-3270','','(993)-725-1216','katie.hoffman@example.com',NULL,8,20,1959,NULL,NULL,2,2,1,19,NULL,NULL,'2011-07-16 02:59:16',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(94,'Mr','Rick','','Kennedy','','7581 Country Club Rd','','Vancouver','MN','','USA','(045) 695-1038','','(534) 739-9684','rick.simpson@example.com','',7,25,1983,NULL,NULL,1,0,0,NULL,0,'2016-11-19 15:42:48','2006-05-25 19:29:47',1,1,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(95,'Mrs','Judith','','Kennedy','','2874 Paddock Way','','Anaheim','IA','','USA','(773) 685-8434','','(384) 824-9114','judith.matthews@example.com','',8,1,1978,NULL,NULL,0,0,0,NULL,0,'2016-11-19 15:42:57','2003-07-08 08:25:48',1,1,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(96,'Mr','Curtis','','Kennedy','','8606 Cherry St','','Bernalillo','GA','','USA','(461) 623-8151','','(361) 282-0616','curtis.ross@example.com','',8,5,1976,NULL,NULL,1,0,0,NULL,0,'2016-11-19 15:43:06','2006-04-08 10:42:12',1,1,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(97,'Mr','Erik','','Kennedy','','9277 Pockrus Page Rd','','Detroit','ND','','USA','(867) 583-3910','','(526) 231-1258','erik.mitchell@example.com','',9,25,1964,NULL,NULL,1,0,0,NULL,0,'2016-11-19 15:43:10','2010-01-28 17:10:25',1,1,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(98,'Mrs','Carrie','','Kennedy','','7713 First Street','','Hayward','FL','','USA','(060)-528-8391','','(465)-239-8937','carrie.knight@example.com',NULL,4,19,1960,NULL,NULL,2,5,5,19,NULL,NULL,'2007-02-16 17:31:50',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(99,'Miss','Amanda','','Black','','4307 Avondale Ave','','Shiloh','CT','','USA','(828)-463-5829','','(207)-736-7509','amanda.black@example.com',NULL,5,18,1966,NULL,NULL,2,1,2,20,NULL,NULL,'2014-05-10 06:07:19',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(100,'Miss','Lena','','Black','','4858 Taylor St','','Manchester','UT','','USA','(747)-292-0200','','(006)-199-3045','lena.walker@example.com',NULL,12,24,1971,NULL,NULL,2,2,2,20,NULL,NULL,'2004-09-29 01:37:47',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(102,'Ms','Samantha','','Black','','9227 Plum St','','Coppell','MA','','USA','(374)-404-6562','','(060)-500-5393','samantha.duncan@example.com',NULL,8,10,2010,NULL,NULL,2,3,2,20,NULL,NULL,'2005-03-07 21:32:47',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(103,'Mrs','Serenity','','Black','','1122 W Belt Line Rd','','Norman','NY','','USA','(795)-160-6735','','(993)-000-0313','serenity.banks@example.com',NULL,12,17,2013,NULL,NULL,2,3,2,20,NULL,NULL,'2014-05-16 11:35:23',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(104,'','Mark','','Smith','','123 Main St.','','Seattle','WA','98121','US','(206) 555-5555','','(206) 555-1234','mark.smith@example.com','',3,31,1980,NULL,NULL,1,1,0,21,0,'2021-04-25 09:41:33','2017-04-15 17:20:21',-1,1,NULL,0,'','','',NULL,1,NULL),
(105,'','Mary','','Smith','','123 Main St.','','Seattle','WA','98121','US','(206) 555-5555','','','','',3,30,1985,NULL,NULL,1,2,0,21,0,'2021-03-21 17:46:45','2017-04-15 17:20:21',-1,1,NULL,1,'','','',NULL,1,NULL),
(106,NULL,'Sam','','Smith','','123 Main St.','','Seattle','WA','98121','US','(206) 555-5555','','','',NULL,0,0,NULL,NULL,NULL,1,3,0,21,NULL,NULL,'2017-04-15 17:20:21',-1,0,NULL,0,NULL,NULL,NULL,NULL,1,NULL),
(107,NULL,'Tony','','Smith','','123 Main St.','','Seattle','WA','98121','US','(206) 555-5555','','','',NULL,0,0,NULL,NULL,NULL,1,3,0,21,NULL,NULL,'2017-04-15 17:20:21',-1,0,NULL,0,NULL,NULL,NULL,NULL,1,NULL),
(114,'','Boby','','Hall','','','','Kansas City','MO','','United States','','','','boby@example.com','',12,21,1950,NULL,NULL,1,0,1,NULL,0,NULL,'2021-04-25 10:32:31',3,0,'2021-04-25',0,'','','',NULL,0,NULL),
(115,'Mr','Michael',NULL,'Turner',NULL,'4590 Maple Ave',NULL,'Austin','TX','78701','US','(512) 555-0148','','','michael.turner@example.com',NULL,8,7,1990,NULL,NULL,1,1,0,23,NULL,NULL,'2021-04-25 10:50:12',-1,0,NULL,0,NULL,NULL,NULL,NULL,1,NULL),
(116,'Mrs','Patricia',NULL,'Turner',NULL,'4590 Maple Ave',NULL,'Austin','TX','78701','US','(512) 555-0148','','','patricia.turner@example.com',NULL,8,7,2000,NULL,NULL,2,2,0,23,NULL,NULL,'2021-04-25 10:50:12',-1,0,NULL,1,NULL,NULL,NULL,NULL,1,NULL),
(123,'','Boby','','Hall','','','','Kansas City','MO','','United States','','','','boby@example.com','',12,21,1950,NULL,NULL,1,0,1,NULL,0,NULL,'2021-04-25 10:56:50',3,0,'2021-04-25',0,'','','',NULL,0,NULL),
(162,'','Boby','','Hall','','','','Kansas City','MO','','United States','','','','boby@example.com','',12,21,1950,NULL,NULL,1,0,1,NULL,0,NULL,'2021-04-25 13:17:35',3,0,'2021-04-25',0,'','','',NULL,0,NULL),
(169,'','Boby','','Hall','','','','Kansas City','MO','','United States','','','','boby@example.com','',12,21,1950,NULL,NULL,1,0,1,NULL,0,NULL,'2021-04-25 16:26:33',3,0,'2021-04-25',0,'','','',NULL,0,NULL),
(178,'','Boby','','Hall','','','','Kansas City','MO','','United States','','','','boby@example.com','',12,21,1950,NULL,NULL,1,0,1,NULL,0,NULL,'2021-04-25 16:59:38',3,0,'2021-04-25',0,'','','',NULL,0,NULL),
(187,'','Boby','','Hall','','','','Kansas City','MO','','United States','','','','boby@example.com','',12,21,1950,NULL,NULL,1,0,1,NULL,0,NULL,'2021-04-25 17:30:35',3,0,'2021-04-25',0,'','','',NULL,0,NULL),
(196,'','Boby','','Hall','','','','Kansas City','MO','','United States','','','','boby@example.com','',12,21,1950,NULL,NULL,1,0,1,NULL,0,NULL,'2021-04-25 17:40:34',3,0,'2021-04-25',0,'','','',NULL,0,NULL),
(205,'','Boby','','Hall','','','','Kansas City','MO','','United States','','','','boby@example.com','',12,21,1950,NULL,NULL,1,0,1,NULL,0,NULL,'2021-04-25 20:09:02',3,0,'2021-04-25',0,'','','',NULL,0,NULL),
(212,'','Boby','','Hall','','','','Kansas City','MO','','United States','','','','boby@example.com','',12,21,1950,NULL,NULL,1,0,1,NULL,0,NULL,'2021-04-25 21:43:48',3,0,'2021-04-25',0,'','','',NULL,0,NULL),
(213,NULL,'Samuel',NULL,'Morris',NULL,'123 Main St.',NULL,'Kansas City','MO','64106','US','',NULL,NULL,'samuel.morris@example.com',NULL,8,7,1990,NULL,NULL,1,1,0,42,NULL,NULL,'2025-01-01 00:00:00',-1,0,NULL,0,NULL,NULL,NULL,NULL,1,NULL),
(214,NULL,'Laura',NULL,'Morris',NULL,'123 Main St.',NULL,'Kansas City','MO','64106','US','',NULL,NULL,'laura.morris@example.com',NULL,8,7,2000,NULL,NULL,1,2,0,42,NULL,NULL,'2025-01-01 00:00:00',-1,0,NULL,1,NULL,NULL,NULL,NULL,1,NULL),
(221,'','Boby','','Hall','','','','Kansas City','MO','','United States','','','','boby@example.com','',12,21,1950,NULL,NULL,1,0,1,NULL,0,NULL,'2021-04-25 21:57:16',3,0,'2021-04-25',0,'','','',NULL,0,NULL),
(228,'','Boby','','Hall','','','','Kansas City','MO','','United States','','','','boby@example.com','',12,21,1950,NULL,NULL,1,0,1,NULL,0,NULL,'2021-04-25 22:50:53',3,0,'2021-04-25',0,'','','',NULL,0,NULL),
(229,'Ms','Jordan',NULL,'Casey',NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,'jordan.casey@example.com',NULL,3,15,1994,NULL,NULL,2,0,0,NULL,NULL,NULL,'2026-07-20 09:15:00',-1,0,NULL,0,NULL,NULL,NULL,NULL,1,NULL),
(900,'Mr','John','','Plainauth','','','','','','','USA','','','','john.plainauth@example.com',NULL,1,1,1980,NULL,NULL,1,1,0,NULL,NULL,NULL,'2024-01-01 00:00:00',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(901,'Ms','Alice','','Noperm','','','','','','','USA','','','','alice.noperm@example.com',NULL,1,1,1985,NULL,NULL,2,1,0,1,NULL,NULL,'2024-01-01 00:00:00',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(902,'Mr','Bob','','Teamleader','','','','','','','USA','','','','bob.teamleader@example.com',NULL,1,1,1990,NULL,NULL,1,1,0,NULL,NULL,NULL,'2024-01-01 00:00:00',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(903,'Mr','Twofa','','Lockout','','','','','','','USA','','','','twofa.lockout@example.com',NULL,1,1,1990,NULL,NULL,1,1,0,NULL,NULL,NULL,'2024-01-01 00:00:00',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(904,'Ms','Grace','','Financeonly','','','','','','','USA','','','','grace.financeonly@example.com',NULL,1,1,1988,NULL,NULL,2,1,0,NULL,NULL,NULL,'2024-01-01 00:00:00',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(905,'Mr','Kyle','','Kioskonly','','','','','','','USA','','','','kyle.kioskonly@example.com',NULL,1,1,1985,NULL,NULL,1,1,0,NULL,NULL,NULL,'2024-01-01 00:00:00',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(906,'Mr','Locale','','Admin','','','','','','','USA','','','','locale-admin@churchcrm.test',NULL,1,1,1980,NULL,NULL,1,1,0,NULL,NULL,NULL,'2024-01-01 00:00:00',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(907,'Mr','Login','','Lockout','','','','','','','USA','','','','login.lockout@example.com',NULL,1,1,1990,NULL,NULL,1,1,0,NULL,NULL,NULL,'2024-01-01 00:00:00',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(910,'Mr','Deceased','','Signin','','','','','','','USA','','','','deceased.user@example.com',NULL,1,1,1980,NULL,'2024-03-01',1,1,0,NULL,NULL,NULL,'2024-01-01 00:00:00',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(911,'Mr','Inactive','','Signin','','','','','','','USA','','','','inactive.user@example.com',NULL,1,1,1980,NULL,NULL,1,1,0,NULL,NULL,NULL,'2024-01-01 00:00:00',1,0,NULL,0,NULL,NULL,NULL,'2024-03-01',0,NULL),
(912,'Mr','Deactivate','','Target','','','','','','','USA','','','','deactivate.target@example.com',NULL,1,1,1980,NULL,NULL,1,1,0,NULL,NULL,NULL,'2024-01-01 00:00:00',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(913,'Ms','Ada','','Adminnofinance','','','','','','','USA','','','','ada.admin.nofinance@example.com',NULL,1,1,1985,NULL,NULL,2,1,0,NULL,NULL,NULL,'2024-01-01 00:00:00',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(914,'Mr','Owen','','Allbutfinance','','','','','','','USA','','','','owen.allbutfinance@example.com',NULL,1,1,1986,NULL,NULL,1,1,0,NULL,NULL,NULL,'2024-01-01 00:00:00',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(915,'Mr','Evan','','Cleanup','','','','','','','USA','','','','email.cleanup@example.com',NULL,1,1,1986,NULL,NULL,1,1,0,NULL,NULL,NULL,'2024-01-01 00:00:00',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(916,'Ms','Paige','','Placesmanager','','','','','','','USA','','','','paige.placesmanager@example.com',NULL,1,1,1988,NULL,NULL,1,1,0,NULL,NULL,NULL,'2024-01-01 00:00:00',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL),
(917,'Mr','Cory','','Coreadmin','','','','','','','USA','','','','cory.coreadmin@example.com',NULL,1,1,1987,NULL,NULL,1,1,0,NULL,NULL,NULL,'2024-01-01 00:00:00',1,0,NULL,0,NULL,NULL,NULL,NULL,0,NULL);


INSERT INTO `pledge_plg` (`plg_plgID`, `plg_FamID`, `plg_FYID`, `plg_date`, `plg_amount`, `plg_schedule`, `plg_method`, `plg_comment`, `plg_DateLastEdited`, `plg_EditedBy`, `plg_PledgeOrPayment`, `plg_fundID`, `plg_depID`, `plg_CheckNo`, `plg_Problem`, `plg_scanString`, `plg_aut_ID`, `plg_aut_Cleared`, `plg_aut_ResultID`, `plg_NonDeductible`, `plg_GroupKey`) VALUES (1,13,22,'2018-03-04',30.00,'Once','CASH','','2018-03-04',1,'Payment',1,1,NULL,NULL,'',0,0,0,0.00,'cash|0|13|1|2018-03-04'),
(2,13,22,'2018-03-04',20.00,'Once','CASH','','2018-03-04',1,'Payment',2,1,NULL,NULL,'',0,0,0,0.00,'cash|0|13|1|2018-03-04'),
(3,13,22,'2018-03-04',100.00,'Once','CASH','','2018-03-04',1,'Payment',3,1,NULL,NULL,'',0,0,0,0.00,'cash|0|13|1|2018-03-04'),
(4,14,22,'2018-03-04',100.00,'Once','CHECK','','2018-03-04',1,'Payment',1,1,127,NULL,'',0,0,0,0.00,'127|0|14|1|2018-03-04'),
(5,20,22,'2018-03-04',500.00,'Once','CHECK','','2018-03-04',1,'Payment',1,2,100,NULL,'',0,0,0,0.00,'100|0|20|1|2018-03-04'),
(6,20,22,'2018-03-04',100.00,'Once','CHECK','','2018-03-04',1,'Payment',2,2,100,NULL,'',0,0,0,0.00,'100|0|20|1|2018-03-04'),
(7,20,22,'2018-03-04',100.00,'Once','CHECK','','2018-03-04',1,'Payment',3,2,100,NULL,'',0,0,0,0.00,'100|0|20|1|2018-03-04'),
(8,20,22,'2018-03-04',25.00,'Once','CHECK','','2018-03-04',1,'Payment',1,3,5532,NULL,'',0,0,0,0.00,'5532|0|20|1|2018-03-04'),
(9,20,22,'2018-03-04',25.00,'Once','CHECK','','2018-03-04',1,'Payment',2,3,5532,NULL,'',0,0,0,0.00,'5532|0|20|1|2018-03-04'),
(10,20,22,'2018-03-04',25.00,'Once','CHECK','','2018-03-04',1,'Payment',3,3,5532,NULL,'',0,0,0,0.00,'5532|0|20|1|2018-03-04'),
(11,1,22,'2018-03-04',300.00,'Once','CHECK','','2018-03-04',1,'Payment',1,3,773,NULL,'',0,0,0,0.00,'773|0|1|1|2018-03-04'),
(12,1,22,'2018-03-04',26.00,'Once','CHECK','','2018-03-04',1,'Payment',2,3,773,NULL,'',0,0,0,0.00,'773|0|1|1|2018-03-04'),
(13,1,22,'2018-03-04',20.00,'Once','CHECK','','2018-03-04',1,'Payment',3,3,773,NULL,'',0,0,0,0.00,'773|0|1|1|2018-03-04'),
(14,9,22,'2018-03-04',50.00,'Once','CASH','','2018-03-04',1,'Payment',1,4,NULL,NULL,'',0,0,0,0.00,'cash|0|9|1|2018-03-04'),
(15,6,22,'2018-03-04',100.00,'Once','CASH','','2018-03-04',1,'Payment',1,5,NULL,NULL,'',0,0,0,0.00,'cash|0|6|1|2018-03-04'),
(16,6,22,'2018-03-04',20.00,'Once','CASH','','2018-03-04',1,'Payment',3,5,NULL,NULL,'',0,0,0,0.00,'cash|0|6|1|2018-03-04'),
(17,10,22,'2018-03-04',90.00,'Once','CASH','','2018-03-04',1,'Payment',1,5,NULL,NULL,'',0,0,0,0.00,'cash|0|10|1|2018-03-04'),
(18,10,22,'2018-03-04',140.00,'Once','CASH','','2018-03-04',1,'Payment',2,5,NULL,NULL,'',0,0,0,0.00,'cash|0|10|1|2018-03-04'),
(19,10,22,'2018-03-04',95.00,'Once','CASH','','2018-03-04',1,'Payment',3,5,NULL,NULL,'',0,0,0,0.00,'cash|0|10|1|2018-03-04'),
(20,9,23,'2019-09-19',11.00,'Quarterly','CASH','','2019-09-09',1,'Pledge',1,NULL,NULL,NULL,'',0,0,0,0.00,'cash|0|9|1|2019-09-19'),
(21,9,23,'2019-09-19',333.00,'Quarterly','CASH','','2019-09-09',1,'Pledge',2,NULL,NULL,NULL,'',0,0,0,0.00,'cash|0|9|1|2019-09-19'),
(22,NULL,25,'2021-04-25',1000.00,'Once','CHECK','','2021-04-25',1,'Payment',1,5,111,NULL,'',0,0,0,0.00,'111|0|0|1|2021-04-25'),
(23,NULL,25,'2021-04-25',1000.00,'Once','CHECK','','2021-04-25',1,'Payment',1,5,111,NULL,'',0,0,0,0.00,'111|1|0|1|2021-04-25'),
(24,NULL,25,'2021-04-25',1000.00,'Once','CHECK','','2021-04-25',1,'Payment',1,5,111,NULL,'',0,0,0,0.00,'111|2|0|1|2021-04-25'),
(25,NULL,25,'2021-04-25',1000.00,'Once','CHECK','','2021-04-25',1,'Payment',1,5,111,NULL,'',0,0,0,0.00,'111|3|0|1|2021-04-25'),
(26,NULL,25,'2021-04-25',1000.00,'Once','CHECK','','2021-04-25',1,'Payment',1,5,111,NULL,'',0,0,0,0.00,'111|4|0|1|2021-04-25'),
(27,NULL,25,'2021-04-25',1000.00,'Once','CHECK','','2021-04-25',1,'Payment',1,5,111,NULL,'',0,0,0,0.00,'111|5|0|1|2021-04-25'),
(28,NULL,25,'2021-04-25',1000.00,'Once','CHECK','','2021-04-25',1,'Payment',1,5,111,NULL,'',0,0,0,0.00,'111|6|0|1|2021-04-25'),
(29,NULL,25,'2021-04-25',1000.00,'Once','CHECK','','2021-04-25',1,'Payment',1,5,111,NULL,'',0,0,0,0.00,'111|7|0|1|2021-04-25'),
(30,NULL,25,'2021-04-25',1000.00,'Once','CHECK','','2021-04-25',1,'Payment',1,5,111,NULL,'',0,0,0,0.00,'111|8|0|1|2021-04-25'),
(31,NULL,25,'2021-04-25',1000.00,'Once','CHECK','','2021-04-25',1,'Payment',1,5,111,NULL,'',0,0,0,0.00,'111|9|0|1|2021-04-25'),
(32,NULL,25,'2021-04-25',1000.00,'Once','CHECK','','2021-04-25',1,'Payment',1,5,111,NULL,'',0,0,0,0.00,'111|10|0|1|2021-04-25'),
(33,NULL,25,'2021-04-25',1000.00,'Once','CHECK','','2021-04-25',1,'Payment',1,5,111,NULL,'',0,0,0,0.00,'111|11|0|1|2021-04-25'),
(34,NULL,25,'2021-04-25',1000.00,'Once','CHECK','','2021-04-25',1,'Payment',1,5,111,NULL,'',0,0,0,0.00,'111|12|0|1|2021-04-25'),
(35,20,21,'2017-06-11',200.00,'Once','CHECK','Dinner tickets','2017-06-11',1,'Payment',1,2,2041,NULL,'',0,0,0,50.00,'2041|2|20|1|2017-06-11');

INSERT INTO `property_pro` (`pro_ID`, `pro_Class`, `pro_prt_ID`, `pro_Name`, `pro_Description`, `pro_Prompt`) VALUES (1,'p',1,'Disabled','has a disability.','What is the nature of the disability?'),
(2,'f',2,'Single Parent','is a single-parent household.',''),
(3,'g',3,'Youth','is youth-oriented.',''),
(4,'g',3,'Scouts','',''),
(5,'f',2,'Home Visit','would like a home visit.','When is a good time?'),
(6,'p',1,'Dietary Needs','has a dietary need.','What should the kitchen know?'),
(8,'p',1,'Dietary Needs','has a dietary need.','What should the kitchen know?'),
(31,'p',1,'Do Not Email','does not receive email.','');


-- locked.user (7) stays locked until 2100: the hash is SHA-256 of '7'.
INSERT INTO `rate_limit_rlm` (`rlm_ID`, `rlm_Bucket`, `rlm_KeyHash`, `rlm_Hits`, `rlm_ResetAt`) VALUES (1,'signin.lockout','7902699be42c8a8e46fbbb4501726517e86b22c56a189f7625a6da49081b2451',1,4102444800);

INSERT INTO `record2property_r2p` (`r2p_pro_ID`, `r2p_record_ID`, `r2p_Value`) VALUES (4,7,''),
(4,8,''),
(1,59,'N/A'),
(1,114,'N/A'),
(1,123,'N/A'),
(1,162,'N/A'),
(1,169,'N/A'),
(1,178,'N/A'),
(1,187,'N/A'),
(1,196,'N/A'),
(1,205,'N/A'),
(1,212,'N/A'),
(1,221,'N/A'),
(1,228,'N/A');


INSERT INTO `tokens` (`token`, `type`, `reference_id`, `valid_until_date`, `remainingUses`) VALUES ('60857719bfd23','password',3,'2021-04-26 10:05:13',1),
('60857f497052c','password',3,'2021-04-26 10:40:09',1),
('60857fb53e96f','password',3,'2021-04-26 10:41:57',1),
('6085a2436f14e','password',3,'2021-04-26 13:09:23',1),
('6085ce0e1e0c4','password',3,'2021-04-26 16:16:14',1),
('6085d38aee1d1','password',3,'2021-04-26 16:39:38',1),
('6085d553a4d50','password',3,'2021-04-26 16:47:15',1),
('6085d5c1b5c6a','password',3,'2021-04-26 16:49:05',1),
('6085d96fe2f87','password',3,'2021-04-26 17:04:47',1),
('6085dccdac282','password',3,'2021-04-26 17:19:09',1),
('6085e06ba44ec','password',3,'2021-04-26 17:34:35',1),
('6086029bea898','password',3,'2021-04-26 20:00:27',1),
('60861832ad541','password',3,'2021-04-26 21:32:34',1),
('60861c0fc4780','password',3,'2021-04-26 21:49:03',1),
('608627f7874a1','verifyFamily',2,'2021-05-02 22:39:51',5),
('608628078bc34','password',3,'2021-04-26 22:40:07',1),
('63ae25e2b31a7','password',3,'2022-12-30 18:42:26',1);

INSERT INTO `user_settings` (`user_id`, `setting_name`, `setting_value`) VALUES (1,'finance.FY','23'),
(7,'ui.first.walk','skipped'),
(8,'ui.first.walk','skipped'),
(27,'ui.first.walk','skipped'),
(95,'ui.first.walk','skipped'),
(96,'ui.first.walk','skipped'),
(900,'ui.first.walk','skipped'),
(901,'ui.first.walk','skipped'),
(902,'ui.first.walk','skipped'),
(903,'ui.first.walk','skipped'),
(904,'ui.first.walk','skipped'),
(905,'ui.first.walk','skipped'),
(906,'ui.first.walk','skipped'),
(907,'ui.first.walk','skipped'),
(910,'ui.first.walk','skipped'),
(911,'ui.first.walk','skipped'),
(912,'ui.first.walk','skipped'),
(913,'ui.first.walk','skipped'),
(914,'ui.first.walk','skipped'),
(916,'ui.first.walk','skipped'),
(917,'ui.first.walk','skipped'),
(1,'finance.show.payments','true'),
(1,'finance.show.pledges','true'),
(1,'finance.show.since','2016-01-01'),
(1,'ui.locale','en_US'),
(1,'ui.table.size','10'),
(3,'finance.FY','23'),
(3,'finance.show.payments','0'),
(3,'finance.show.pledges','0'),
(3,'finance.show.since','2016-01-01'),
(3,'ui.locale','en_US'),
(3,'ui.style','skin-yellow-light'),
(3,'ui.table.size','10'),
(95,'finance.FY','20'),
(95,'finance.show.payments','0'),
(95,'finance.show.pledges','0'),
(95,'finance.show.since','2016-01-01'),
(95,'ui.style','skin-blue'),
(95,'ui.table.size','10');

-- Install.sql ships ui.style=auto for the admin; the seeded admin runs skin-red,
-- matching usr_Style in user_usr.
UPDATE `user_settings` SET `setting_value` = 'skin-red' WHERE `user_id` = 1 AND `setting_name` = 'ui.style';

INSERT INTO `user_usr` (`usr_per_ID`, `usr_Password`, `usr_NeedPasswordChange`, `usr_LastLogin`, `usr_LoginCount`, `usr_FailedLogins`, `usr_AddRecords`, `usr_EditRecords`, `usr_DeleteRecords`, `usr_ManageGroups`, `usr_Finance`, `usr_ManageFundraisers`, `usr_ManageMinistries`, `usr_ManageMyMinistries`, `usr_Notes`, `usr_Admin`, `usr_SearchLimit`, `usr_Style`, `usr_showPledges`, `usr_showPayments`, `usr_showSince`, `usr_defaultFY`, `usr_currentDeposit`, `usr_UserName`, `usr_apiKey`, `usr_apiKeyPrefix`, `usr_SearchFamily`, `usr_TwoFactorAuthSecret`, `usr_TwoFactorAuthLastKeyTimestamp`, `usr_TwoFactorAuthRecoveryCodes`, `usr_TwoFactorAuthGracePeriodStart`, `usr_LastPortalActivity`, `usr_PortalCalendarToken`, `usr_PortalCalendarSelection`) VALUES (1,'$2y$12$e3o8rmvWUYdgzUNB/AAMK.pRvT9rwsIZx4wYB0brOmVPB1UL.HA5S',0,'2026-04-10 12:28:02',375,0,0,0,0,0,0,0,0,0,0,1,10,'skin-red',1,1,'2016-01-01',23,1,'Admin','ddf04ab0889e7b84391537fc515223e2981a089e7df9850febcd59e97eeac7de','ajGwpy8P',0,NULL,NULL,NULL,NULL,NULL,NULL,NULL),
(3,'$2y$12$uWQcp6KU7C4JCTaVH.0hiekfpga36yBVhXG8.M/w9u3MmvHt/NWi2',0,'2025-11-30 02:08:31',2,0,1,1,1,1,1,1,0,1,1,0,10,'skin-yellow-light',0,0,'2016-01-01',26,0,'tony.wade@example.com','f6531bad647de3740fb469cfc0d2686fcf63022215c2b2c468e683d3f587d254','JZJApQ9X',NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL),
(7,'$2y$12$e3o8rmvWUYdgzUNB/AAMK.pRvT9rwsIZx4wYB0brOmVPB1UL.HA5S',0,'2016-01-01 00:00:00',0,99,1,1,0,0,0,0,0,0,0,0,10,'skin-blue',0,0,'2016-01-01',26,0,'locked.user',NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL),
(8,'$2y$12$e3o8rmvWUYdgzUNB/AAMK.pRvT9rwsIZx4wYB0brOmVPB1UL.HA5S',1,'2016-01-01 00:00:00',0,0,1,1,0,0,0,0,0,0,0,0,10,'skin-blue',0,0,'2016-01-01',26,0,'mustchange.user',NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL),
(27,'$2y$12$e3o8rmvWUYdgzUNB/AAMK.pRvT9rwsIZx4wYB0brOmVPB1UL.HA5S',0,'2016-01-01 00:00:00',0,0,0,0,0,0,0,0,0,0,0,0,10,'skin-blue',0,0,'2016-01-01',26,0,'twofa_user',NULL,NULL,NULL,'def50200923f831141edcddb9e69c79f4ef68b1f0cdd9acf4223f286f2c6ab7e0f09d397cabc831fdaa5bee117f409a50090ae4ea6ff51203508d29b59869396f303d5fd3cf14fe76cf85dba9c85735750aa4f312e1ab29caa60a15bb1b76aecb4a7be50423d2867e49a69ec',NULL,NULL,NULL,NULL,NULL,NULL),
(95,'$2y$12$7R0MqgyidzOqzXPrGbYdkO.y/decFpwSJM..fznzzvT4wiZqaJE4q',0,'2022-12-29 21:01:30',0,0,1,1,0,0,0,0,0,1,0,0,10,'skin-blue',0,0,'2016-01-01',26,0,'judith.matthews@example.com','76b3a2fef3243aba80df9eee8a015cbf3d24d9ac45c2a4d50d9d671ea3841288','judithMa',NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL),
(96,'$2y$12$e3o8rmvWUYdgzUNB/AAMK.pRvT9rwsIZx4wYB0brOmVPB1UL.HA5S',0,'2016-01-01 00:00:00',0,0,0,0,1,0,1,0,0,0,0,0,10,'skin-blue',0,0,'2016-01-01',26,0,'finance.nofundraiser','4c3fc5cc679bdc7e06ff01aa259c826111e48de117bff17850647d4736b8427d','financeN',NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL),
(900,'$2y$12$e3o8rmvWUYdgzUNB/AAMK.pRvT9rwsIZx4wYB0brOmVPB1UL.HA5S',0,'2024-01-01 00:00:00',0,0,0,0,0,0,0,0,0,0,1,0,10,'skin-blue',0,0,'2016-01-01',26,0,'john.plainauth@example.com','1552f8acb1df3f6278e2e927bb07b6899e42ebd3e6041b31007d044191ae267b','plainAut',NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL),
(901,'$2y$12$e3o8rmvWUYdgzUNB/AAMK.pRvT9rwsIZx4wYB0brOmVPB1UL.HA5S',0,'2024-01-01 00:00:00',0,0,0,0,0,0,0,0,0,0,0,0,10,'skin-blue',0,0,'2016-01-01',26,0,'noperm.user','b4bf318be3f8d36fd8ec083e5000122bffcd56164a0e77279dcc39a56d91724a','noPermUs',NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL),
(902,'$2y$12$e3o8rmvWUYdgzUNB/AAMK.pRvT9rwsIZx4wYB0brOmVPB1UL.HA5S',0,'2024-01-01 00:00:00',0,0,0,0,0,0,0,0,0,0,0,0,10,'skin-blue',0,0,'2016-01-01',26,0,'teamleader.user','cb9078e2002f7a01b818c7fee07ad9b5d938ed1ea903b0d8da35c4e8ccdd010d','teamLead',NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL),
(903,'$2y$12$e3o8rmvWUYdgzUNB/AAMK.pRvT9rwsIZx4wYB0brOmVPB1UL.HA5S',0,'2024-01-01 00:00:00',0,0,0,0,0,0,0,0,0,0,0,0,10,'skin-blue',0,0,'2016-01-01',26,0,'twofa_lockout_user',NULL,NULL,NULL,'def50200923f831141edcddb9e69c79f4ef68b1f0cdd9acf4223f286f2c6ab7e0f09d397cabc831fdaa5bee117f409a50090ae4ea6ff51203508d29b59869396f303d5fd3cf14fe76cf85dba9c85735750aa4f312e1ab29caa60a15bb1b76aecb4a7be50423d2867e49a69ec',NULL,NULL,NULL,NULL,NULL,NULL),
(904,'$2y$12$e3o8rmvWUYdgzUNB/AAMK.pRvT9rwsIZx4wYB0brOmVPB1UL.HA5S',0,'2024-01-01 00:00:00',0,0,0,0,0,0,1,0,0,0,0,0,10,'skin-blue',0,0,'2016-01-01',26,0,'grace.financeonly@example.com','46cf4ca996a5d69a806d6053024e823569bed97f3f2a1907ff1cd62c1c7ff1d6','financeO',NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL),
(905,'$2y$12$e3o8rmvWUYdgzUNB/AAMK.pRvT9rwsIZx4wYB0brOmVPB1UL.HA5S',0,'2024-01-01 00:00:00',0,0,0,0,0,1,0,0,0,0,0,0,10,'skin-blue',0,0,'2016-01-01',26,0,'kyle.kioskonly@example.com','f1a298768eb095892658ee48521dbe0bd3d887353c2ba32e18a3657b72b7783e','manageGr',NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL),
(906,'$2y$12$e3o8rmvWUYdgzUNB/AAMK.pRvT9rwsIZx4wYB0brOmVPB1UL.HA5S',0,'2024-01-01 00:00:00',0,0,0,0,0,0,0,0,0,0,0,1,10,'skin-blue',0,0,'2016-01-01',10,0,'locale-admin@churchcrm.test','8283826a1d62afc93e19b8ef852255103f5582ca33bed6e9b495a12c71c68ba1','localeAd',NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL),
(907,'$2y$12$e3o8rmvWUYdgzUNB/AAMK.pRvT9rwsIZx4wYB0brOmVPB1UL.HA5S',0,'2024-01-01 00:00:00',0,0,0,0,0,0,0,0,0,0,0,0,10,'skin-blue',0,0,'2016-01-01',26,0,'login_lockout_user',NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL),
(910,'$2y$12$e3o8rmvWUYdgzUNB/AAMK.pRvT9rwsIZx4wYB0brOmVPB1UL.HA5S',0,'2024-01-01 00:00:00',0,0,0,0,0,0,0,0,0,0,0,0,10,'skin-blue',0,0,'2016-01-01',26,0,'deceased.user','76a3701e17d41776cb2216b21e2b94f2c6d7a489c83acd926dc0a47ab85db24f','deceased',NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL),
(911,'$2y$12$e3o8rmvWUYdgzUNB/AAMK.pRvT9rwsIZx4wYB0brOmVPB1UL.HA5S',0,'2024-01-01 00:00:00',0,0,0,0,0,0,0,0,0,0,0,0,10,'skin-blue',0,0,'2016-01-01',26,0,'inactive.user','00c9eea02a49a9544031128591845694be1b168d7bfc1357dc327a5aa8e5a828','inactive',NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL),
(912,'$2y$12$e3o8rmvWUYdgzUNB/AAMK.pRvT9rwsIZx4wYB0brOmVPB1UL.HA5S',0,'2024-01-01 00:00:00',0,0,0,0,0,0,0,0,0,0,0,0,10,'skin-blue',0,0,'2016-01-01',26,0,'deactivate.target',NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL),
(913,'$2y$12$e3o8rmvWUYdgzUNB/AAMK.pRvT9rwsIZx4wYB0brOmVPB1UL.HA5S',0,'2024-01-01 00:00:00',0,0,0,0,0,0,0,0,0,0,0,1,10,'skin-blue',0,0,'2016-01-01',26,0,'ada.admin.nofinance@example.com','15d9617b814403098ca408918873ab68dc8ff8903b10f82a8272ffe9db8ee12e','adminNoF',NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL),
(914,'$2y$12$e3o8rmvWUYdgzUNB/AAMK.pRvT9rwsIZx4wYB0brOmVPB1UL.HA5S',0,'2024-01-01 00:00:00',0,0,1,1,1,1,0,0,1,1,1,0,10,'skin-blue',0,0,'2016-01-01',26,0,'owen.allbutfinance@example.com','581a558d1e87e537bdf58cbc0523b82f93c9039a2316f1147aec5bf92a4e1ff5','allButFi',NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL),
(915,'$2y$12$e3o8rmvWUYdgzUNB/AAMK.pRvT9rwsIZx4wYB0brOmVPB1UL.HA5S',0,'2024-01-01 00:00:00',0,0,0,0,0,0,0,0,0,0,0,0,10,'skin-blue',0,0,'2016-01-01',26,0,'email.cleanup@example.com',NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL),
(916,'$2y$12$e3o8rmvWUYdgzUNB/AAMK.pRvT9rwsIZx4wYB0brOmVPB1UL.HA5S',0,'2024-01-01 00:00:00',0,0,0,0,0,0,0,0,0,0,0,0,10,'skin-blue',0,0,'2016-01-01',26,0,'paige.placesmanager@example.com',NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL),
(917,'$2y$12$e3o8rmvWUYdgzUNB/AAMK.pRvT9rwsIZx4wYB0brOmVPB1UL.HA5S',0,'2024-01-01 00:00:00',0,0,0,0,0,0,0,0,0,0,0,0,10,'skin-blue',0,0,'2016-01-01',26,0,'cory.coreadmin@example.com','b4d02dc8389a6ef0c28994765402833ffcabbdedfd24a8668ee5e9f67623c11a','coreAdmi',NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL);

INSERT INTO `user_role_uro` (`uro_usr_ID`, `uro_rol_ID`, `uro_AssignedBy_usr_ID`, `uro_AssignedAt`)
SELECT 916, `rol_ID`, 1, '2024-01-01 00:00:00' FROM `role_rol` WHERE `rol_Key` = 'places-manager';

INSERT IGNORE INTO `role_rol` (`rol_Key`, `rol_Name`, `rol_Kind`) VALUES ('administrator', 'Administrator', 'builtin');

INSERT INTO `user_role_uro` (`uro_usr_ID`, `uro_rol_ID`, `uro_AssignedBy_usr_ID`, `uro_AssignedAt`)
SELECT 917, `rol_ID`, 1, '2024-01-01 00:00:00' FROM `role_rol` WHERE `rol_Key` = 'administrator';


INSERT INTO `userconfig_ucfg` (`ucfg_per_id`, `ucfg_id`, `ucfg_name`, `ucfg_value`, `ucfg_type`, `ucfg_tooltip`, `ucfg_permission`, `ucfg_cat`) VALUES (1,0,'bEmailMailto','1','boolean','User permission to send email via mailto: links','TRUE',''),
(3,0,'bEmailMailto','1','boolean','User permission to send email via mailto: links','TRUE',''),
(3,10,'bAddEvent','','boolean','Allow user to add new event','FALSE','SECURITY'),
(95,0,'bEmailMailto','1','boolean','User permission to send email via mailto: links','TRUE',''),
(95,10,'bAddEvent','','boolean','Allow user to add new event','FALSE','SECURITY'),
(915,0,'bEmailMailto','1','boolean','User permission to send email via mailto: links','TRUE','');

INSERT INTO `version_ver` (`ver_ID`, `ver_version`, `ver_update_start`, `ver_update_end`) VALUES (1,'3.5.0','2019-02-10 20:14:23',NULL),
(2,'3.5.2','2019-09-10 22:54:56','2019-09-10 22:54:56'),
(3,'3.5.4','2019-10-11 22:45:35','2019-10-11 22:45:35'),
(4,'4.0.0','2020-06-16 13:11:20','2020-06-16 13:11:20'),
(5,'4.1.0','2020-06-16 13:11:20','2020-06-16 13:11:21'),
(6,'4.2.3','2020-10-17 01:46:16','2020-10-17 01:46:16'),
(7,'4.3.1','2020-11-23 18:55:02','2020-11-23 18:55:02'),
(8,'4.3.2','2020-12-10 01:57:09','2020-12-10 01:57:09'),
(9,'4.4.0','2021-03-21 17:44:23','2021-03-21 17:44:23'),
(10,'4.4.1','2021-05-09 13:58:09','2021-04-27 13:58:09'),
(11,'4.4.2','2021-05-09 13:58:09','2021-04-27 13:58:09'),
(12,'4.4.3','2021-05-09 13:58:09','2021-04-27 13:58:09'),
(13,'4.4.4','2021-07-08 13:58:09','2021-07-08 13:58:09'),
(14,'4.4.5','2021-07-09 13:58:09','2021-07-09 13:58:09'),
(15,'4.5.0','2021-07-09 13:58:09','2021-09-03 13:58:09'),
(16,'4.5.1','2022-12-03 14:02:00','2022-12-03 14:02:00'),
(17,'4.5.2','2022-12-28 21:42:20','2022-12-28 21:42:20'),
(18,'4.5.3','2023-01-01 20:32:08','2023-01-01 20:32:08'),
(19,'5.0.0','2023-05-06 17:29:55','2023-05-06 17:29:55'),
(20,'5.0.5','2023-10-21 19:04:42','2023-10-21 19:04:42'),
(21,'5.1.0','2023-10-31 23:33:49','2023-10-31 23:33:49'),
(22,'5.2.2','2023-11-05 12:28:43','2023-11-05 12:28:43'),
(23,'5.2.3','2023-11-16 12:39:14','2023-11-16 12:39:14'),
(24,'5.3.0','2023-11-18 11:10:21','2023-11-18 11:10:21'),
(25,'5.3.1','2023-11-21 02:04:10','2023-11-21 02:04:10'),
(27,'5.4.0','2023-12-03 20:27:58','2023-12-03 20:27:58'),
(29,'5.4.3','2024-01-03 23:24:10','2024-01-03 23:24:10'),
(30,'5.5.0','2024-01-03 23:43:18','2024-01-03 23:43:18'),
(31,'5.6.0','2024-03-07 20:35:26','2024-03-07 20:35:26'),
(32,'5.7.0','2024-03-08 11:58:40','2024-03-08 11:58:40'),
(33,'5.8.0','2024-04-25 14:50:41','2024-04-25 14:50:41'),
(35,'5.9.0','2024-07-13 17:23:00','2024-07-13 17:23:00'),
(36,'5.17.0','2024-07-13 17:23:02','2025-03-28 17:23:02'),
(37,'5.18.0','2025-05-10 20:09:48','2025-05-10 20:09:48'),
(38,'5.19.0','2025-09-01 13:44:08','2025-09-01 13:44:08'),
(39,'5.20.0','2025-10-11 15:27:51','2025-10-11 15:27:51'),
(40,'5.21.0','2025-10-13 02:54:08','2025-10-13 02:54:08'),
(41,'5.22.0','2025-10-20 00:31:20','2025-10-20 00:31:20'),
(42,'6.0.0','2025-11-01 21:56:03','2025-11-01 21:56:03'),
(43,'6.0.1','2025-11-15 20:47:13','2025-11-15 20:47:13'),
(44,'6.0.2','2025-11-16 01:28:56','2025-11-16 01:28:56'),
(45,'6.1.0','2025-11-21 02:25:12','2025-11-21 02:25:12'),
(46,'6.2.0','2025-11-21 04:32:38','2025-11-21 04:32:38'),
(47,'6.3.0','2025-11-27 02:22:39','2025-11-27 02:22:39'),
(48,'6.4.0','2025-12-06 02:24:41','2025-12-06 02:24:41'),
(49,'6.5.0','2025-12-13 00:20:35','2025-12-13 00:20:35'),
(50,'6.5.1','2025-12-14 17:34:29','2025-12-14 17:34:29'),
(51,'6.5.2','2025-12-15 00:59:49','2025-12-15 00:59:49'),
(52,'6.5.3','2025-12-15 01:26:13','2025-12-15 01:26:13'),
(53,'6.5.4','2025-12-15 01:31:56','2025-12-15 01:31:56'),
(55,'6.6.0','2025-12-21 00:24:18','2025-12-21 00:24:18'),
(56,'6.6.1','2025-12-26 17:36:40','2025-12-26 17:36:40'),
(57,'6.7.0','2025-12-29 16:58:20','2025-12-29 16:58:20'),
(58,'6.7.1','2026-01-19 18:05:17','2026-01-19 18:05:17'),
(59,'6.7.2','2026-01-25 21:24:56','2026-01-25 21:24:56'),
(60,'6.7.3','2026-01-30 02:27:27','2026-01-30 02:27:27'),
(61,'6.8.0','2026-01-31 16:57:37','2026-01-31 16:57:37'),
(62,'6.8.1','2026-02-01 21:22:06','2026-02-01 21:22:06'),
(63,'7.0.0','2026-02-07 18:19:35','2026-02-07 18:19:35'),
(64,'7.0.1','2026-02-28 01:03:43','2026-02-28 01:03:43'),
(65,'7.0.2','2026-03-05 00:33:03','2026-03-05 00:33:03'),
(66,'7.0.3','2026-03-10 00:56:16','2026-03-10 00:56:16'),
(67,'7.0.4','2026-03-18 17:06:40','2026-03-18 17:06:40'),
(68,'7.0.5','2026-03-18 19:28:55','2026-03-18 19:28:55'),
(69,'7.1.0','2026-03-19 19:04:36','2026-03-19 19:04:36'),
(70,'7.1.1','2026-04-05 14:36:43','2026-04-05 14:36:43'),
(71,'7.1.2','2026-04-06 18:47:07','2026-04-06 18:47:07'),
(72,'7.2.0','2026-04-10 12:27:54','2026-04-10 12:27:54'),
(73,'7.2.1','2026-04-13 21:25:56','2026-04-13 21:25:56'),
(74,'7.2.2','2026-04-17 00:16:04','2026-04-17 00:16:04'),
(75,'7.2.3','2026-04-23 05:18:45','2026-04-23 05:18:45'),
(76,'7.3.0','2026-04-25 15:27:48','2026-04-25 15:27:48'),
(77,'7.3.1','2026-04-26 16:11:39','2026-04-26 16:11:39'),
(78,'7.3.2','2026-04-30 19:48:51','2026-04-30 19:48:51'),
(79,'7.3.3','2026-05-03 16:08:58','2026-05-03 16:08:58'),
(80,'7.4.0','2026-05-11 02:55:53','2026-05-11 02:55:53'),
(81,'7.4.1','2026-07-14 00:00:00','2026-07-14 00:00:00'),
(82,'7.4.3','2026-07-14 00:00:00','2026-07-14 00:00:00'),
(83,'7.5.0','2026-07-18 00:15:21','2026-07-18 00:15:21'),
(84,'7.5.1','2026-07-19 20:21:34','2026-07-19 20:21:34'),
(85,'7.6.0','2026-07-26 20:10:55','2026-07-26 20:10:55'),
(86,'7.6.1','2026-08-09 23:38:27','2026-08-09 23:38:27'),
(87,'7.6.2','2026-08-17 15:46:03','2026-08-17 15:46:03'),
(88,'7.6.3','2026-08-25 18:13:07','2026-08-25 18:13:07'),
(89,'7.6.4','2026-09-01 03:49:05','2026-09-01 03:49:05'),
(90,'7.7.0','2026-09-01 18:33:45','2026-09-01 18:33:45'),
(91,'7.7.1','2026-09-19 05:49:02','2026-09-19 05:49:02'),
(92,'7.8.0','2026-09-26 19:44:44','2026-09-26 19:44:44'),
(93,'7.8.1','2026-10-10 20:13:31','2026-10-10 20:13:31'),
(94,'7.8.2','2026-10-18 23:31:54','2026-10-18 23:31:54'),(95,'7.8.3','2026-10-25 17:26:57','2026-10-25 17:26:57'),(96,'7.8.4','2026-11-05 23:50:03','2026-11-05 23:50:03'),(97,'7.8.5','2026-11-12 20:16:14','2026-11-12 20:16:14'),(98,'7.8.6','2026-11-17 02:16:50','2026-11-17 02:16:50'),(99,'7.8.7','2026-11-22 07:29:19','2026-11-22 07:29:19'),(100,'7.8.8','2026-11-23 07:45:53','2026-11-23 07:45:53'),(101,'7.9.0','2026-11-25 21:50:59','2026-11-25 21:50:59'),(102,'7.9.1','2026-12-15 07:40:05','2026-12-15 07:40:05'),(103,'7.9.2','2026-12-22 08:37:14','2026-12-22 08:37:14'),(104,'7.9.3','2026-12-22 23:12:47','2026-12-22 23:12:47'),(105,'7.10.0','2026-12-27 19:25:44','2026-12-27 19:25:44');

-- Keep bulk geocoding fast. All ordinary seed addresses have coordinates so the
-- dedicated Main Street family below is the only address the batch geocodes.
UPDATE `family_fam`
SET `fam_Latitude` = 39.8283, `fam_Longitude` = -98.5795
WHERE `fam_DateDeactivated` IS NULL
  AND `fam_Address1` IS NOT NULL
  AND TRIM(`fam_Address1`) != ''
  AND (`fam_Latitude` IS NULL OR `fam_Latitude` = 0);

UPDATE `person_per`
SET `per_Latitude` = 39.8283, `per_Longitude` = -98.5795
WHERE `per_DateDeactivated` IS NULL
  AND `per_Address1` IS NOT NULL
  AND TRIM(`per_Address1`) != ''
  AND (`per_Latitude` IS NULL OR `per_Latitude` = 0);

INSERT INTO `family_fam` (`fam_ID`, `fam_Name`, `fam_Address1`, `fam_City`, `fam_State`, `fam_Zip`, `fam_Country`, `fam_DateEntered`, `fam_EnteredBy`, `fam_EditedBy`, `fam_SendNewsLetter`, `fam_Latitude`, `fam_Longitude`, `fam_GeocodeTriedAt`) VALUES
(45, 'Geocode Test Family', '123 Main St', 'Kansas City', 'MO', '64106', 'United States', '2026-11-08 00:00:00', 1, 1, 'FALSE', NULL, NULL, NULL)
ON DUPLICATE KEY UPDATE
    `fam_Address1` = VALUES(`fam_Address1`),
    `fam_City` = VALUES(`fam_City`),
    `fam_State` = VALUES(`fam_State`),
    `fam_Zip` = VALUES(`fam_Zip`),
    `fam_Country` = VALUES(`fam_Country`),
    `fam_Latitude` = VALUES(`fam_Latitude`),
    `fam_Longitude` = VALUES(`fam_Longitude`),
    `fam_GeocodeTriedAt` = VALUES(`fam_GeocodeTriedAt`);

INSERT INTO `person_per` (`per_ID`, `per_FirstName`, `per_LastName`, `per_Gender`, `per_fam_ID`, `per_DateEntered`, `per_EnteredBy`, `per_EditedBy`, `per_NeedsReview`) VALUES
(908, 'Geocode', 'Test Member', 1, 45, '2026-11-08 00:00:00', 1, 1, 0)
ON DUPLICATE KEY UPDATE
    `per_FirstName` = VALUES(`per_FirstName`),
    `per_LastName` = VALUES(`per_LastName`),
    `per_Gender` = VALUES(`per_Gender`),
    `per_fam_ID` = VALUES(`per_fam_ID`),
    `per_DateDeactivated` = NULL;

-- Install.sql ships the seven types with ids 4-7 inactive; the specs use them active.
UPDATE `important_date_type_idt` SET `idt_Active` = 1 WHERE `idt_ID` IN (4, 5, 6, 7);
INSERT INTO `person_important_date_pid` (`pid_ID`, `pid_per_ID`, `pid_idt_ID`, `pid_Month`, `pid_Day`, `pid_Year`, `pid_Note`, `pid_DateEntered`, `pid_EnteredBy`, `pid_DateLastEdited`, `pid_EditedBy`) VALUES
(1,6,1,4,6,1980,'Easter service','2026-11-01 10:00:00',1,NULL,NULL),
(2,7,1,6,15,1975,NULL,'2026-11-01 10:00:00',1,NULL,NULL),
(3,8,2,9,18,2016,NULL,'2026-11-01 10:00:00',1,NULL,NULL),
(4,14,1,5,21,NULL,'Year not recorded','2026-11-01 10:00:00',1,NULL,NULL),
(5,16,3,5,15,2016,NULL,'2026-11-01 10:00:00',1,NULL,NULL),
(6,28,5,2,29,2024,NULL,'2026-11-01 10:00:00',1,NULL,NULL),
(7,9,2,1,12,2016,'Infant dedication','2026-11-01 10:00:00',1,NULL,NULL),
(8,10,2,3,8,2015,NULL,'2026-11-01 10:00:00',1,NULL,NULL),
(9,18,1,7,19,1975,NULL,'2026-11-01 10:00:00',1,NULL,NULL),
(10,21,3,8,24,2015,'Confirmed with the youth class','2026-11-01 10:00:00',1,NULL,NULL),
(11,26,5,11,2,2005,'Youth retreat','2026-11-01 10:00:00',1,NULL,NULL),
(12,34,1,12,13,1990,NULL,'2026-11-01 10:00:00',1,NULL,NULL),
(13,43,1,3,30,1986,NULL,'2026-11-01 10:00:00',1,NULL,NULL),
(14,30,2,1,26,2013,NULL,'2026-11-01 10:00:00',1,NULL,NULL),
(15,23,3,12,1,2022,NULL,'2026-11-01 10:00:00',1,NULL,NULL);
INSERT INTO `family_important_date_fid` (`fid_ID`, `fid_fam_ID`, `fid_idt_ID`, `fid_Month`, `fid_Day`, `fid_Year`, `fid_Note`, `fid_DateEntered`, `fid_EnteredBy`, `fid_DateLastEdited`, `fid_EditedBy`) VALUES
(1,3,7,10,7,2012,NULL,'2026-11-01 10:00:00',1,NULL,NULL),
(2,5,7,3,15,2019,'New home','2026-11-01 10:00:00',1,NULL,NULL),
(3,9,7,8,3,2021,NULL,'2026-11-01 10:00:00',1,NULL,NULL),
(4,13,7,12,20,2015,NULL,'2026-11-01 10:00:00',1,NULL,NULL);

-- Next ids preserve the established fixture allocation.
ALTER TABLE `calendars` AUTO_INCREMENT = 95;
ALTER TABLE `donateditem_di` AUTO_INCREMENT = 11;
ALTER TABLE `fundraiser_fr` AUTO_INCREMENT = 8;
ALTER TABLE `multibuy_mb` AUTO_INCREMENT = 2;
ALTER TABLE `paddlenum_pn` AUTO_INCREMENT = 9;
ALTER TABLE `donationfund_fun` AUTO_INCREMENT = 5;
ALTER TABLE `eventcountnames_evctnm` AUTO_INCREMENT = 8;
ALTER TABLE `events_event` AUTO_INCREMENT = 5;
ALTER TABLE `event_attend` AUTO_INCREMENT = 3;
ALTER TABLE `family_fam` AUTO_INCREMENT = 46;
ALTER TABLE `group_grp` AUTO_INCREMENT = 50;
ALTER TABLE `important_date_type_idt` AUTO_INCREMENT = 8;
ALTER TABLE `person_important_date_pid` AUTO_INCREMENT = 16;
ALTER TABLE `family_important_date_fid` AUTO_INCREMENT = 5;
ALTER TABLE `menu_links` AUTO_INCREMENT = 4;
ALTER TABLE `pledge_plg` AUTO_INCREMENT = 36;
ALTER TABLE `propertytype_prt` AUTO_INCREMENT = 5;
ALTER TABLE `property_pro` AUTO_INCREMENT = 32;

/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
INSERT INTO `volunteer_ministry_vmin` (`vmin_ID`, `vmin_Name`, `vmin_Description`, `vmin_Active`, `vmin_CreatedDate`, `vmin_CreatedBy_per_ID`, `vmin_HelpWanted`, `vmin_HelpWantedText`, `vmin_SundaySchool`) VALUES
(1,'Seeded Hospitality','Welcome and refreshments',1,'2026-01-01 00:00:00',NULL,0,NULL,0);

INSERT INTO `volunteer_team_vtem` (`vtem_ID`, `vtem_vmin_ID`, `vtem_Name`, `vtem_Description`, `vtem_Active`, `vtem_grp_ID`) VALUES
(1,1,'Seeded Greeters','Greets at the door',1,NULL);

INSERT INTO `volunteer_position_vpos` (`vpos_ID`, `vpos_vmin_ID`, `vpos_vtem_ID`, `vpos_Name`, `vpos_Description`, `vpos_Active`, `vpos_Recruiting`, `vpos_SelfAssignable`, `vpos_Order`) VALUES
(1,1,1,'Seeded Door Greeter','Welcomes people at the door',1,0,1,0);

INSERT INTO `volunteer_qualification_vqal` (`vqal_ID`, `vqal_per_ID`, `vqal_vpos_ID`, `vqal_Active`, `vqal_GrantedDate`, `vqal_GrantedBy_per_ID`, `vqal_Notes`) VALUES
(1,2,1,1,'2026-01-01 00:00:00',NULL,'Seeded qualification');

INSERT INTO `volunteer_schedule_vsch` (`vsch_ID`, `vsch_vmin_ID`, `vsch_vtem_ID`, `vsch_Name`, `vsch_LinkMode`, `vsch_event_type_id`, `vsch_TitleFilter`, `vsch_grp_ID`, `vsch_event_id`, `vsch_StartOffsetMinutes`, `vsch_EndOffsetMinutes`, `vsch_WindowStart`, `vsch_WindowEnd`, `vsch_Active`, `vsch_OneOff`) VALUES
(1,1,1,'Seeded Sunday service','ministry',NULL,NULL,NULL,NULL,0,0,'2026-01-01',NULL,1,0);

INSERT INTO `volunteer_occurrence_vocc` (`vocc_ID`, `vocc_vsch_ID`, `vocc_event_id`, `vocc_OccurrenceDate`, `vocc_Status`, `vocc_Notes`, `vocc_GeneratedDate`) VALUES
(1,1,NULL,'2099-01-04','scheduled','Seeded occurrence','2026-01-01 00:00:00');

INSERT INTO `volunteer_assignment_vasg` (`vasg_ID`, `vasg_vocc_ID`, `vasg_vpos_ID`, `vasg_per_ID`, `vasg_vreq_ID`, `vasg_Status`, `vasg_Source`, `vasg_AssignedDate`, `vasg_AssignedBy_per_ID`, `vasg_RespondedDate`, `vasg_Replaces_vasg_ID`, `vasg_Notes`) VALUES
(1,1,1,2,NULL,'accepted','coordinator','2026-01-01 00:00:00',NULL,NULL,NULL,'Seeded assignment');

SET @sunday = CURDATE() - INTERVAL (DAYOFWEEK(CURDATE()) - 1) DAY;
SET @fy = YEAR(CURDATE()) - 1996;

-- Recent and upcoming activity, dated relative to today so it never goes stale.
-- Services: 8 past Sundays, the latest one, and 6 ahead.
INSERT INTO `events_event` (`event_type`, `event_title`, `event_desc`, `event_start`, `event_end`)
SELECT 1, 'Sunday Service', 'Weekly worship', TIMESTAMP(@sunday + INTERVAL (CAST(seq AS SIGNED) - 8) WEEK, '10:30:00'), TIMESTAMP(@sunday + INTERVAL (CAST(seq AS SIGNED) - 8) WEEK, '12:00:00')
FROM seq_0_to_14;

INSERT INTO `events_event` (`event_type`, `event_title`, `event_desc`, `event_start`, `event_end`)
VALUES (2, 'Youth Night', 'Games and dinner', TIMESTAMP(@sunday + INTERVAL 5 DAY, '18:30:00'), TIMESTAMP(@sunday + INTERVAL 5 DAY, '20:30:00'));

INSERT INTO `calendar_events` (`calendar_id`, `event_id`)
SELECT 1, `event_id` FROM `events_event` WHERE `event_title` IN ('Sunday Service', 'Youth Night');

-- Attendance for past services; the mix changes week to week.
INSERT INTO `event_attend` (`event_id`, `person_id`, `checkin_date`, `checkout_date`)
SELECT e.`event_id`, p.`per_ID`, e.`event_start`, e.`event_end`
FROM `events_event` e
JOIN `person_per` p ON p.`per_fam_ID` > 0 AND (p.`per_ID` + e.`event_id`) % 3 <> 0
WHERE e.`event_title` = 'Sunday Service' AND e.`event_start` < NOW();

-- A deposit per past Sunday, ten family gifts each. The newest one stays open.
INSERT INTO `deposit_dep` (`dep_ID`, `dep_Date`, `dep_Comment`, `dep_Closed`, `dep_Type`)
SELECT 101 + seq, @sunday - INTERVAL seq WEEK, 'Sunday offering', seq > 0, 'Bank'
FROM seq_0_to_11;

INSERT INTO `pledge_plg` (`plg_FamID`, `plg_FYID`, `plg_date`, `plg_amount`, `plg_schedule`, `plg_method`, `plg_comment`, `plg_DateLastEdited`, `plg_EditedBy`, `plg_PledgeOrPayment`, `plg_fundID`, `plg_depID`, `plg_NonDeductible`, `plg_GroupKey`)
SELECT f.`fam_ID`, YEAR(d.`dep_Date`) - 1996, d.`dep_Date`, 25 + (f.`fam_ID` * 7 + d.`dep_ID`) % 10 * 10, 'Once', 'CASH', '', d.`dep_Date`, 1, 'Payment', 1, d.`dep_ID`, 0, CONCAT('cash|manual|', f.`fam_ID`, '|', d.`dep_ID`)
FROM `deposit_dep` d
JOIN `family_fam` f ON f.`fam_ID` IN (11, 12, 13, 14, 16, 17, 18, 19)
WHERE d.`dep_ID` >= 101;

-- This fiscal year's pledges, so pledge reports have something to compare against.
INSERT INTO `pledge_plg` (`plg_FamID`, `plg_FYID`, `plg_date`, `plg_amount`, `plg_schedule`, `plg_method`, `plg_comment`, `plg_DateLastEdited`, `plg_EditedBy`, `plg_PledgeOrPayment`, `plg_fundID`, `plg_NonDeductible`, `plg_GroupKey`)
SELECT `fam_ID`, @fy, MAKEDATE(YEAR(CURDATE()), 1), 2400, 'Monthly', 'CHECK', '', CURDATE(), 1, 'Pledge', 1, 0, CONCAT('pledge|manual|', `fam_ID`)
FROM `family_fam` WHERE `fam_ID` IN (11, 12, 13, 14, 16, 17, 18, 19);

-- Upcoming volunteer dates for the seeded schedule.
INSERT INTO `volunteer_occurrence_vocc` (`vocc_vsch_ID`, `vocc_event_id`, `vocc_OccurrenceDate`, `vocc_GeneratedDate`)
SELECT 1, `event_id`, DATE(`event_start`), NOW() FROM `events_event`
WHERE `event_title` = 'Sunday Service' AND `event_start` > NOW();

/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;
