# Fleet

Administrators work on many servers at once, and always see a plan before anything happens.

Made by [Zrzur](https://zrzur.com), part of [Bloxent](https://github.com/bloxent): extensions and a new look for Pterodactyl v2.

![The list of all servers with filters, labels and the bar for the chosen ones](art/page.webp)

## What you get

- A list of all servers with what they do and use right now. Filter by node, game, state, label, owner or words, sort by size and use, group with totals.
- Your own labels in the colours of the theme, and saved views, for you or for all administrators.
- Choose some servers, or all that match, and start, stop, restart, force stop, send a command, move, suspend, reinstall, delete, or change limits and owner.
- **End dates.** Give servers a day they end: the owner gets an email before (by default 7 days and 1 day), on the day, and when it is suspended after the days of grace. A later date renews it and lifts the suspension that the end had caused. Above the console its people see how long is left. Deleting after the suspension is only possible for one server at a time, after typing its name. Whoever set the date must still have the right when it comes; otherwise nothing happens and the list says so. Servers sold by Shop have Shop's own end dates and are left alone. Times are looked at every five minutes, by the panel's scheduler
- **One command to many consoles**, with the plan first and a result for each server. Only running servers hear it; what the game answers stands in its console, not in Fleet
- **Delete many servers** after the plan and after typing their number
- A plan first: what changes, what cannot be done and why, and what the nodes have promised before and after.
- Live progress with pause, stop and go on, a new plan for those that failed, and a history of who did what.
- Limits and owners can be taken back.
- Made for thousands of servers: one plan takes up to 10,000.

Seven languages: English, Arabic, German, French, Spanish, Russian, Chinese. The panel takes the entry in the menu ("Fleet") from the package, so
that one word stays English unless the extension Languages is installed.

## Every feature in pictures

### See the plan first

Nothing has happened yet. The plan says which servers go, which do not and why, and how full each node becomes.

![The plan for a move with totals, reasons and the room on both nodes](art/plan.webp)

### Watch it work

What is done, what is in work and what failed, server by server.

![Work in progress with a bar and the servers below](art/work.webp)

### Change limits

Set memory, processor, disk and the number of backups to a value, or make them more or less by an amount.

![The dialog for new limits](art/limits.webp)

### Look back

Who did what, when, and what came of it.

![The history](art/history.webp)

### End dates

Give servers a day they end: letters before it, days of grace, then suspension, and renewing brings them back.

![The page End dates with servers that run, are past their day or are suspended](art/ends.webp)

![The line above the console that says until when a server runs](art/countdown.webp)

One command to many servers, with what came of it on each:

![A command sent to six servers, done on four and not possible on two](art/results.webp)

### In Arabic and on a phone

<img src="art/arabic.webp" width="66%" alt="The list in Arabic, from right to left"> <img src="art/phone.webp" width="26%" alt="The list on a phone">

## What always holds

- **Every step goes through the panel's own services**, the same that its buttons use. Fleet has no way of its own into a node.
- **"Done" is what was seen.** A server runs when its node says so. It has moved when the panel says so, not when the transfer was asked for.
- **A server is in one piece of work at a time.** When two administrators begin plans with the same servers, the second one is told who has them.
- **What changed since the plan is left alone.** Limits or an owner that somebody else changed in the meantime are not written over.
- When the queue of the panel is killed, the scheduler goes on with the work within about two minutes. A move or a reinstallation whose answer got lost is not said a second time on a guess.
- A queue worker of the panel that was started while the database was down does not know any extension. Work then stands still, without a word on the page,
  until the queue worker is restarted (restarting the panel does that).
- When a node does not answer, its servers wait and the others go on. After ten minutes they count as failed.
- One that fails does not stop the others, unless you choose "Pause when one fails". For moves and reinstallations that is on at first.
- Stop leaves what waits as it is. What has begun is seen to its end.

## Moving

The panel moves a server only while it is off. Fleet stops it in the ordinary way, waits until the node says that it is off, moves it, and starts it again if it
ran before (you can switch that off). Memory, disk and free ports are checked for the plan and again right before each move. Small servers go first. You choose how many
move at once on each node, and both nodes of a move are counted.

Know this before you begin:

- **Backups on the node stay there.** The panel does not move them. The plan counts them.
- Where the same port is not free, the server gets another one. The plan shows both. A port that is written into a variable or a file of the server is not changed.
- A transfer that has begun cannot be called back: the panel has no way to do that.
- Empty folders do not travel: the nodes copy files. A game makes its folders again when it starts.
- When a node is restarted in the middle of a transfer, or the panel is away at the moment a transfer ends (a restart, an update), the panel may never hear how
  it ended. The server then stays "transferring" in the panel, and its files are still on the old node. After an hour Fleet says so and lets the other servers
  of the plan go on.
- A transfer that broke off can leave part of the files on the new node. A later move to the same node puts its files beside them; the plan warns you.
- When a move fails, the server stays where it was and is started again if it ran.

When the panel is slow, refuses too many requests, or something else answers in its place, the page says so and offers to try again. A list that could
not be read anew stays on the screen, with a note that it is the last one. When a file of the page does not arrive, for one because Fleet was updated while
the page was open, "Try again" loads the whole page anew, and what you had chosen is gone.

## Install

You need Pterodactyl v2.

**In the panel.** Download the `.pteroext` file of the [newest release](https://github.com/bloxent/fleet/releases/latest). In the admin area open **Extensions**, press **Install**,
choose the file and tick **Enable after install**. For an update do the same with the newer file; the panel asks before it replaces the old one.

**With one press.** Our page [Bloxent](https://github.com/bloxent/bloxent#install) in the admin area lists all our extensions, installs and updates them, and goes back when
you do not like a version. You bring it into the panel once.

**With one line.** [blx](https://github.com/bloxent/bloxent) is our tool for the machine the panel runs on. It installs, updates and takes back:

    blx install https://github.com/bloxent/fleet

The panel's scheduler (cron) and its queue have to run, as Pterodactyl asks for anyway. The database has to be MySQL or MariaDB.

## Rights

Only root administrators reach the page, and only they see "Fleet" in the menu. Besides that each action needs the panel's own rights, asked when a plan is made and again before every single server:

| Action | Rights |
|---|---|
| Everything | `admin:servers.read`, `admin:servers.update` |
| Move | also `admin:nodes.read`, `admin:allocations.read` |
| Change owner | also `admin:users.read` |

When whoever began a piece of work loses these rights, it pauses, and somebody who has them can go on. Reinstalling asks twice: the second time you type the number of servers.
What was begun, paused and stopped is in the panel's activity log, and so are changes of limits, owners, suspensions and reinstallations, for each server.

## With News

With the extension News you can tell the owners of the servers in a plan. They, and the people who share these servers with them, see one note in the panel
for the whole plan, in their own language, at the servers that are concerned. It goes when the work is over, at the latest a day after it began, and is taken
back when the work is called off before it begins. News sends no emails for it. Without News nothing changes.

## What is kept

Labels, views and the history stand in tables of their own. Plans that nobody began are deleted after a day, the history after a year. When you remove the extension these tables go,
and your servers stay as they are:

    blx remove fleet

## Tests

`tests/run.sh <panel>` runs everything on a test panel against two pretended nodes that it makes and removes itself; the part `tell` needs News.
`tests/ui.mjs` makes every request of the pages wrong on purpose, in a browser on a test panel.

## Help

This is part of [Bloxent](https://github.com/bloxent), a volunteer project by [Zrzur](https://zrzur.com), the open-source group chat for friends and communities.
Questions and wishes: the issues here, or the [Zrzur server](https://zrzur.cc/zrzur).

## Licence

[PolyForm Perimeter 1.0.0](LICENSE). Copyright (c) 2026 [Zrzur](https://zrzur.com). In plain words (the licence itself is what counts):

- You may use it for free, also on a panel you earn money with.
- You may read the code, change it for yourself, and send changes back.
- You may not sell it, sell a changed version, or offer something in its place, not even for free.
- The notice with our name stays in every copy.
- Parts that came from others keep their own licence. They are named in the file.

The source is open to read; it is not "open source" in the sense of the Open Source Initiative, because of the third point.

The line "Bloxent by Zrzur" has to stay visible. Where it is removed or hidden, the extensions of Bloxent stop until it is back. The panel, its servers and its files are not touched, and nothing is sent to us. Other changes to the code are allowed as the license says.
