# Demo events and attendance

The demo import adds 12 weeks of history and 12 upcoming weeks to the Church Events, Sunday School, and Youth Ministry calendars. The weekly fixtures cover worship, all five Sunday School classes, youth group, Scout troop meetings, and adult Bible study. The calendar also includes one-off events such as a food drive and a community supper.

## Events

Each row in `events.csv` defines one event or a weekly series.

| Column                               | Meaning                                                                                                                                         |
| ------------------------------------ | ----------------------------------------------------------------------------------------------------------------------------------------------- |
| `id`                                 | Stable fixture key used to seed check-ins.                                                                                                      |
| `category`                           | Event type name. The import reuses or creates the type.                                                                                         |
| `title`, `description`, `event_text` | Event name, short summary, and HTML details.                                                                                                    |
| `start_offset_days`                  | Day offset from the import date for a one-off event. Absolute `start` and `end` columns are a fallback.                                         |
| `start_time`, `duration_minutes`     | Local start time and duration of a relative event.                                                                                              |
| `weekday`                            | Day name such as `Sunday`. Relative dates move forward to the first matching day.                                                               |
| `weekly`                             | `true` expands the fixture into the 12 previous and 12 upcoming occurrences of its weekday. The import date stays available for one-off events. |
| `link_groups`                        | Semicolon-separated names from `groups.json` that form the event's audience.                                                                    |
| `attended_fraction`                  | Target fraction of the roster to check in for events that have ended. A weekly series varies this target by up to 12 percentage points.         |
| `attendance_scope`                   | `congregation` samples from all active, living people imported with the demo. An empty value samples from the event's linked groups.            |
| `inactive`, `external_url`           | Optional inactive flag and event URL.                                                                                                           |
| `calendars`                          | Semicolon-separated fixture IDs from `calendars.csv`.                                                                                           |

Each weekly series uses fixed seeds to keep a core of regulars and rotate other attendees. The importer saves a person-level check-in for each attendee. Upcoming events start with empty attendance.

To explore the seeded history, open **People Reports → Attendance**, choose a date range covering the past 12 weeks, and select **Church Service**. To see one class, select **Sunday School** and the class's group. The report shows weekly headcounts and individual percentages for the chosen scope.

## Calendars

The importer reuses church calendars with matching names. Rows in `calendars.csv` with `portal` set to `true` become the calendars shown in the Member Portal. The `id` joins the fixture rows. The database stores the calendar name and colors.

## Volunteer schedules

`volunteers.json` assigns teams and positions to the demo events. A schedule matches the event type and title, or the linked Sunday School class, within the scheduling horizon. The assignment fixtures reference their schedule's upcoming occurrences by number, starting at 1. The import records assignment and reminder notifications as skipped.

`attendees.csv` and `locations.csv` are reference fixtures.
