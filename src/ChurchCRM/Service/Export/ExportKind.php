<?php

namespace ChurchCRM\Service\Export;

/**
 * Church-sized exports. One record or a fixed template is not a kind here and stays a direct download.
 */
final class ExportKind
{
    public const PEOPLE_DIRECTORY = 'people.directory';
    public const PEOPLE_REPORT_CSV = 'people.report-csv';
    public const PEOPLE_LABELS = 'people.labels';
    public const PEOPLE_NAME_TAGS = 'people.name-tags';
    public const PEOPLE_NEWSLETTER_LABELS = 'people.newsletter-labels';
    public const PEOPLE_CONFIRM_LABELS = 'people.confirm-labels';
    public const PEOPLE_CONFIRMATION = 'people.confirmation';
    public const ADMIN_PEOPLE_CSV = 'admin.people-csv';
    public const ADMIN_CHMEETINGS = 'admin.chmeetings';
    public const GROUPS_DIRECTORY = 'groups.directory';
    public const GROUPS_PHOTO_BOOK = 'groups.photo-book';
    public const GROUPS_CLASS_LIST = 'groups.class-list';
    public const GROUPS_CLASS_ATTENDANCE = 'groups.class-attendance';
    public const GROUPS_SS_EMAIL = 'groups.ss-email';
    public const GROUPS_SS_CLASSLIST = 'groups.ss-classlist';
    public const FINANCE_ADVANCED_DEPOSIT = 'finance.advanced-deposit';
    public const FINANCE_ENVELOPES = 'finance.envelopes';
    public const FINANCE_FAMILY_PLEDGE_SUMMARY = 'finance.family-pledge-summary';
    public const FINANCE_MISSING_PLEDGES = 'finance.missing-pledges';
    public const FINANCE_PLEDGE_COMPARISON = 'finance.pledge-comparison';
    public const FINANCE_PLEDGE_REMINDERS = 'finance.pledge-reminders';
    public const FINANCE_VOTING_MEMBERS = 'finance.voting-members';
    public const FINANCE_ZERO_GIVERS = 'finance.zero-givers';
    public const FINANCE_GIVING_BY_PERSON = 'finance.giving-by-person';
    public const FINANCE_EXPENSES = 'finance.expenses';
    public const FINANCE_DEPOSITS_CSV = 'finance.deposits-csv';

    /** @var list<string> */
    public const ALL = [
        self::PEOPLE_DIRECTORY,
        self::PEOPLE_REPORT_CSV,
        self::PEOPLE_LABELS,
        self::PEOPLE_NAME_TAGS,
        self::PEOPLE_NEWSLETTER_LABELS,
        self::PEOPLE_CONFIRM_LABELS,
        self::PEOPLE_CONFIRMATION,
        self::ADMIN_PEOPLE_CSV,
        self::ADMIN_CHMEETINGS,
        self::GROUPS_DIRECTORY,
        self::GROUPS_PHOTO_BOOK,
        self::GROUPS_CLASS_LIST,
        self::GROUPS_CLASS_ATTENDANCE,
        self::GROUPS_SS_EMAIL,
        self::GROUPS_SS_CLASSLIST,
        self::FINANCE_ADVANCED_DEPOSIT,
        self::FINANCE_ENVELOPES,
        self::FINANCE_FAMILY_PLEDGE_SUMMARY,
        self::FINANCE_MISSING_PLEDGES,
        self::FINANCE_PLEDGE_COMPARISON,
        self::FINANCE_PLEDGE_REMINDERS,
        self::FINANCE_VOTING_MEMBERS,
        self::FINANCE_ZERO_GIVERS,
        self::FINANCE_GIVING_BY_PERSON,
        self::FINANCE_EXPENSES,
        self::FINANCE_DEPOSITS_CSV,
    ];

    private function __construct()
    {
    }
}
