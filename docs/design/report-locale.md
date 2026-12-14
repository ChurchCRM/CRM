# Report locale contract

Every downloaded or generated PDF and report is a document of the church,
not a view belonging to the person who produced it. Which locale it renders
in is settled here; a report that renders in any other locale is a bug.

## Reports render in the church locale

Every PDF and report (giving statements, directories, letters, and the
rest) renders in the church's configured locale, set at Admin → System →
Localization. There is one locale per install, and every report uses it.

- A report never renders in the signed-in user's locale. Who clicks
  Download must not change the document's language, dates, numbers, or
  currency formats.
- Any report path that reads the session or user locale is a defect.
  Reviewers: that one check is the test for this contract.

## Why

A giving statement or a directory is handed to a member, filed, or printed
for the office. It has to read the same no matter which staff member
produced it, and it has to match the church's own language and formats. A
document that changes with the viewer's preferences is not a record.

## Fonts follow the locale

Each shipped locale names its mPDF font in `src/locale/locales.json`. The
release bundle carries exactly the union of the fonts the shipped locales
name, and nothing more. Text a locale's named font cannot render falls
back to the English base font. Adding a locale, or changing the font it
names, changes the bundle; `locales.json` is the single source for both.
