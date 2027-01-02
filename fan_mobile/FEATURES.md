# Rally Hub fan app: features, data and rules

Written for the organisers and whoever maintains Rally Hub. It covers the iPhone and Android app
(`fan_mobile/`) and fan.rally-hub.app (`fan_app/fan_hub.js`), which show the same data.

## Audit: the product brief against the app (January 2027)

| Brief item | State | Where |
|---|---|---|
| Events, start lists, live and final results, live map, itinerary, split times | Existing | Home, Results, Live map, More |
| Spectator guide (GPS points, parking, walk, facilities, restricted areas, photos, directions) | Existing | More › Spectator guide; entered in fan_app_admin.php |
| Safety and emergency contacts | Existing, free for everyone | More › Safety |
| My crews, compare crews, championship, winners, fan zone, supporter card, packages | Existing | Home, More |
| **A. Live activity feed**: starts, finishes, leaders, stage winners, penalties, retirements, announcements | Existing | Live tab |
| A. Red flags and stage cancellations in the feed | **Added** (free for everyone: safety) | Live tab |
| A. Result amendments in the feed | **Added** | Live tab |
| **B. Driver profiles** (photo, car, class, championship, points, history, wins, podiums) | Existing | tap a crew › profile |
| B. Stage wins per event and in total | **Added** | profile |
| **C. Event archive** (past events, final classifications, stage results, winners, photos) | Existing | More › Other events; Championship › winners |
| **D. Compare**: stage by stage, splits, gaps, positions, faster-stage count | Existing | More › Compare |
| D. Historical head-to-head | **Added** | Compare, bottom |
| **3. Live / Provisional / Official / Amended** result status | **Added** | Results (status box) |
| 3. Last-updated time; results change history and audit trail | **Added** | Results › "Show changes" |
| 3. Offline copy with "last updated" | Existing | every screen |
| 3. Low-data mode; configurable update interval | **Added** | More › Settings |
| 3. Push notification preferences | Existing | More › Alerts |
| Subscriber message by SMS (Africa's Talking) | **Changed**: SMS first, WhatsApp as backup | server |

Still open (needs organiser content or a decision, not code): event videos in the archive,
sponsored content slots, and a fastest-split item in the feed.

## Result status: what fans see

| Status | When | Meaning shown to fans |
|---|---|---|
| Live · provisional | the event is running today | times come in as crews finish and can still change |
| Provisional | the event date has passed but it is not closed | times can still change |
| Official | the event's status is **completed** (closed by the organisers) | official classification |
| Official · amended | a time or penalty changed after it became official | official, changed after publishing, with the changes listed |

Rally Hub never invents a time. Only times from the timing system are shown. GPS positions on the
map are never used as stage times. Split times are marked PROVISIONAL or OFFICIAL.

### Change history (audit trail)

Every time a crew's stage time or penalty changes **after it was already shown**, the server records
the old and new value and the time (table `fan_app_result_log`). New times arriving as crews finish
are not changes. Fans see the list under Results › "Show changes". Changes made after the results
became official are marked "after the official results" and turn the status to Amended.

To reopen an event (status back to active), the status returns to Provisional.

Test it on the server (it uses a made-up event and cleans up after itself):

```bash
cd /var/www/html && php tools/test_fan_results_status.php
```

## Low-data mode and update interval (More › Settings)

- **Low-data mode**: photos and posters load only when tapped, live screens refresh at most once
  a minute, and the offline copy of the event refreshes every 30 minutes instead of 10.
- **Live updates**: Automatic, Once a minute, or Only when I pull down.
- Opening a screen or pulling down always loads the latest, whatever the setting.

## What is free and what is for members

Free for everyone: event information, itinerary, final results, safety and emergency contacts,
official announcements, red flags and stage cancellations, the championship and the fan zone.
For fan members: live stage-by-stage results during the rally, the full live feed (starts,
finishes, leaders, penalties), My crews, compare and split times, the spectator guide, alerts and the
supporter card.

## Messages when someone subscribes

When a fan starts a free trial or pays for a package, they get a text message by **Africa's
Talking SMS** (WhatsApp is used only if the SMS cannot go). Check and resend on the server:

```bash
cd /var/www/html && php tools/fan_sms_check.php
```

`--test=07XXXXXXXX` sends a test SMS to that number; `--resend --apply` sends the message to
subscribers of the last 7 days who never got it (for example after the SMS balance ran out).
