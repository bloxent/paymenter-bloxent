# Bloxent for Paymenter

One page in the admin area of your shop with all extensions of Bloxent for Paymenter. Put them in, update them and take them back with one press. By Bloxent, part of Zrzur.

<!-- cover -->
![Bloxent for Paymenter: everything of your shop on one page](art/cover.png)
<!-- /cover -->

- **One press** puts in one extension, or a whole kit for a hosting shop.
- **What does not work goes back by itself.** Before every step the page keeps a copy of the files and the database, and looks afterwards whether the shop still answers.
- **Take back** any of the last ten steps, with the database or without it. It says first that you have to sign in again.
- **Checked files only.** Every file is compared with the checksum in our list before it is opened. A file that wants to go anywhere but its own folder is refused.
- **It never takes what is not ours.** Other extensions of your shop stay as they are.
- **Removing asks first,** and says what is lost with it.
- Only administrators who may manage extensions see it.
- Seven languages.

<!-- pictures -->
## In pictures

### Everything of your shop on one page

What is there, what is new, and one button for all updates.

![The page Bloxent with new versions and installed extensions](art/page.webp)

### Each one with its state

Settings, pause, remove. Before every step the database and the old files are copied.

![The installed extensions, each with its icon and state](art/shop.webp)

### Check the shop

Looks at the things that break shops most often and says in plain words what to do.

![The result of a check](art/check.webp)

<!-- /pictures -->

## Put it in

1. Unpack the file into `extensions/Others/Bloxent`.
2. Turn on **Bloxent** in the admin area under *Extensions*.
3. Open *Bloxent* in the menu.

Do you work on the command line? `blx` does the same: `blx shop install <name>`. Both can be used side by side, one waits for the other.

Paymenter in Docker keeps `extensions` and `themes` only when they are volumes. The page says so when they are not.

Tried with Paymenter 1.6.3 in Docker. Not tried: a shop on shared web space without a shell.

## Another list

In the settings a list of your own can be named, in the shape of our `paymenter.json`. Only do that for a list you trust: what comes from it runs in your shop.

## Test it

`tests/run.sh <container>` runs all checks in a local Paymenter. Never on a shop with customers.
