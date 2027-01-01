# Upgrading

Support starts at `2.0.0`, the first supported release of
`middag-io/wordpress`.

The [`CHANGELOG`](CHANGELOG.md) and the "Consumer impact" section of each
[release](https://github.com/middag-io/middag-php-wordpress/releases) record what
changed before `2.0.0`. They are history, not an upgrade guide.

## Within the 2.0 release candidates

The 2.0 line is not stable yet, and a release candidate may change the
`@api` surface without a deprecation first. Each change is listed here.

### 2.0.0-rc.29

- A login deletes the session that the person had as a visitor. Before, it only expired the cookie, and the record stayed until its lifetime. Nothing of it ever passed to the session of the login, and that does not change. There is no option to keep it. Keep what has to be there on both sides of a login, such as a cart, in a table of your plugin, with its key in a cookie of your plugin, and not in the session.

### 2.0.0-rc.28

Needs `middag-io/framework` 2.0.0-rc.52.

**You must update all the plugins of a site that carry this library in the same window.** The
format of the shared transactions changes here, and does not change again in the 2.x. While a plugin
with a release candidate from before this one is active beside a plugin with this one:

- Only one of the two opens transactions: in each request, the one that uses the database through the library first. The other one reads and writes, and gets a `WordPressDatabaseException` when it opens one. So the plugin that is refused may change from one request to the next.
- The administration may show nothing. This version finds an older plugin only after that one used the database through the library in the same request, and an older one has no notice. Its message says that the state "was left by another copy of middag-io/wordpress". On a page of the administration where nobody used the database before the notices, the older plugin is the one that is refused afterwards.
- An older plugin that changes a table inside a transaction of a plugin with this version saves that transaction half way. The plugin with this version then says that part of the work may be saved.

What changes in this version:

- An e-mail and a call to another system are refused also inside the transaction of another plugin, and the cache respects it. Use `afterCommit()`, or a message to a queue in the same database.
- `WpDbDeltaSchemaBuilderAdapter` and `WpSchemaUpgrader` refuse with `WpTransactionOpenException` while a transaction is open, of your plugin or of another one. Before, the change of the tables saved that transaction half way. Change the tables outside a transaction.
- A page that starts while a transaction is open does not upgrade the tables: the plugin starts with the ones of before, the log says so, and the next request upgrades them.
- `WpKernel::uninstall()` is refused before its first step while another plugin saves. Nothing is removed, and the administrator reads to try again. Call it from `uninstall.php`, and not with `register_uninstall_hook()`, which does not run it again.
- When the work of a transaction fails and the server had already ended that transaction, a `WordPressDatabaseException` says that part of the work may be saved. The failure of the work is among its previous ones. Before, you got that failure alone. When the library knew it before and your code throws an exception of its own, that exception reaches you as it is, and the log of errors says it.
- **Inside a transaction that WordPress or a plugin opened straight through `$wpdb`, `transaction()` is a part of it.** Before, it saved that transaction. Now nothing is saved when your call ends: who opened the transaction saves it or undoes it.
  - The work of `afterCommit()` does not run there, inside or outside a `transaction()` of yours, and the log names your plugin. Outside one, it ran at once. Send a message to a queue in the same database, which is saved or undone with the rest.
  - **Do not clear a cache in `afterCommit()`.** There the clearing would not run, and the old value would stay. Clear the cache of the framework directly: the library does it after the commit, and once more after the other code ended its transaction.
  - When that transaction ends before your work, you get a `WpOuterTransactionEndedException`, from `executeGraceful()` too. Let it pass: part of the work may be saved.
  - A change of the tables, and `WpKernel::uninstall()`, are refused there too.
  - With `SET autocommit = 0` a transaction is always open. There the work of `afterCommit()` never runs, and a change of the tables is sent, which saves what is open. The log says both.
  - In a test of `WP_UnitTestCase`, the rows of your plugin are undone after each test, and the work of `afterCommit()` does not run.
- `deleteItem()`, `deleteItems()` and `clear()` of the cache on transients answer `false` when the database kept the row, such as one that another connection holds. They answered `true`. The log has the cause. `DebugSwitch::turnOff()` throws then. The other entries are cleared. A process that goes on, such as a worker, tries that one again after 30 seconds, at its next write or clearing in the cache. A short request does not, and neither does a worker that only reads, and the old value may be read until it expires.
- A clearing on transients answers `false` when the connection to the database is lost, or the database takes no write at all, as one that only reads or has a full disk, and the cache is not asked for 30 seconds. **The answer changed:** it was `true`, and for a lost connection the log had nothing. The first reading after those 30 seconds clears first what was not cleared, and may wait for a row that another connection holds.
- A failure of the database or of the object cache to write or delete a session goes to the log, as an error. `save()` does not throw for it. An anonymous visitor who emptied the session has the cookie expired. One who changed it goes on with another record and a new cookie. When that one is refused too, only the change is lost, and what the visitor took out of the session may come back. For a logged-in person, or after the headers were sent, the record of before stays.
- `WpSessionStorage` takes a `LoggerInterface` as the fourth argument. The container gives it.
- `middaglib_transaction_state` of `$wpdb` has `version` 2, and `middaglib_after_commit` and `middaglib_transaction_boundaries` are gone. Nothing outside the library writes them.

### 2.0.0-rc.27

Needs `middag-io/framework` 2.0.0-rc.49. Read its `UPGRADING.md` too: a closure of yours in
`htmlBootstrap` no longer receives the name of the attribute.

- The first page of Inertia is in `<script type="application/json" data-page="<component>-app">`: code that reads `dataset.page` of the `<div>` reads that element, and an entry file on the client 3 gives no `page`.
- `Mail\WpMailTransport` is `@internal`: use Symfony's `MailerInterface` or `TransportInterface`.
- `Http\WpInputTimeZoneProvider` is `@internal`: use the framework's `InputTimeZoneProviderInterface`, or `wp_timezone()`.
- `Http\WpExceptionRenderer` is `@internal`: use the framework's `ExceptionRendererInterface`.
- `Http\Client\WpHttpOptions` is `@internal`: use Symfony's `HttpClientInterface`.
- `Bus\WpActionSchedulerTransportFactory` and `Bus\WpFailureTransportFactory` are `@internal`: use the DSN of the transport.
- `Http\Session\WpSessionHooks`, `Http\Session\WpSessionGarbageCollector`, `Bus\WpRecurringScheduler`, `Bus\WpMessengerUninstaller` and `Diagnostics\FailureTableCheck` are `@internal`: the kernel calls them.
- `Exception\HookRegistrationException` is `@internal`, and nothing throws it: use `Exception\WordPressAdapterException`.
- `CommentDto`, `MediaAttachmentDto`, `TaxonomyDto` and `TermDto` are `@internal`: use a class of your plugin.
- `WpPrivateDirectory::pluginSlug()` is gone: call `WpPluginOptions::pluginSlug()`.
- A key or an index of a table that names its fields in `columns` is refused, with an error that names it: write `fields`.
- `dropIndex()` needs the columns of the index, as its third argument, and refuses when the index with that name covers others. An index that does not exist is not an error any more.
- A form larger than `post_max_size` is a 413, also in a page of the administration and in a callback of `WpCallbackGate::enforce()`. It was a 403 that spoke of the token or of an expired link.
- The id of a request has 32 characters, and had 16: make room for it where you keep it.

### 2.0.0-rc.26

Needs `middag-io/framework` 2.0.0-rc.48. Read its `UPGRADING.md` too: `props['meta']` of a
form is an object there.

- **The text of an e-mail that `wp_mail()` did not send is the library's own.** The message of
  `RefusedRecipientsException` had what WordPress said, with the addresses, the names and the
  subject hidden. Now it says only that the e-mail was not sent, and how many recipients were
  refused or are unknown. `refused` and `unknown` have the same recipients as before.
  What to do: code that looks for the reason in `getMessage()` reads `getDebug()`. That text
  may have data of a person, so do not write it in a log.
- **A notice waits for the page that shows it.** The library puts nothing back in the session
  any more, because the framework reads the messages only for an Inertia page.
  What to do: a page that is not of Inertia and shows the notices reads them with
  `getFlashBag()->all()`. One that does not show them no longer spends them.
- **`failed retry` takes the turn of a recurring command.** While another run of it did not
  end, it repeats nothing, says so and ends with 3, and the message stays in the failures.
  What to do: a script that repeats failures reads the 3 as "try later".

### 2.0.0-rc.25

Needs `middag-io/framework` 2.0.0-rc.47.

- **A redirect to another site is a full page visit.** On an Inertia visit, a common redirect
  to another scheme, host or port, such as a payment page, answers 409 with
  `X-Inertia-Location`, and the browser opens the page there. Before, only
  `InertiaAdapter::location()` did it. A redirect inside the site does not change.
  What to do: nothing. A test that expects 302 or 303 there expects 409 now.
- **An erasure no longer removes a message whose delivery was lost.** Action Scheduler
  marks such an action `failed`, and the library runs a copy of it. The privacy tool took it
  as work that failed for good and erased it, so the work was lost. Now it stays until it
  runs, and the answer says why. The old action goes in the next erasure.
  What to do: nothing. An erasure that ran in 2.0.0-rc.24 may have removed work of that
  person that was waiting to run again.
- **A recurring command that goes to a queue has one run at a time.** Before, only what ran
  in the tick had the turn, and a queue that was late received the same work again at each
  time. Now the next run is skipped, with a `warning`, until the queued one ends or fails for
  good. The same is true for `recurring run`. A worker that dies keeps the turn until its
  delivery is repeated and ends, 24 hours at most after the last sign of the work.
  A copy of the site, or a change of the prefix of its tables, takes the turn along with the
  other options. The turn has the hour at which it ends, so the copy waits for that hour at
  the most, and the log has a line then.
  What to do: nothing, unless a plugin needs the runs to overlap: then send the work from a
  WP-Cron hook of its own (`CronRegistrar`).
- **On a site without Action Scheduler, a message is no longer lost when another one is
  scheduled during long work.** WordPress keeps every WP-Cron event in one option and writes
  it whole, from what the process read at its start. So work that ended put the old list
  back, and what another visit had scheduled meanwhile was gone. Now the list is read again
  right before each write, for the events of every plugin of the site. Each write costs one
  more query, of that option alone. With a persistent object cache it is of every option
  that WordPress loads at the start of a page, which weighs on a site with megabytes of them
  and many events. Reading the events costs nothing more.
- **There, two visits at the same moment no longer run one message twice.** One of them takes
  a lock of the database for the message, and the other leaves it alone. The same holds for
  work of more than 5 minutes: its copy waits while the work goes on.
  What to do for these two: nothing. The lock is of the database, so it also holds with a
  persistent object cache, and in a network each site has its own. On a database with no named
  locks it does not hold. Handlers stay idempotent: delivery is at least once. Two writes at
  the very same moment can still lose one event, so a site with many messages uses Action
  Scheduler.
- **The copy of a person says in words why a message stays,** in `kept_because`, beside the
  code in `kept_after_erasure`.

### 2.0.0-rc.24

Needs `middag-io/framework` 2.0.0-rc.45.

- **The messages and the sessions of the plugin are in the privacy tool of WordPress,** as
  `acme-shop:middag.messages` (a plugin with a queue or a failure table) and
  `acme-shop:middag.sessions` (every plugin). An export has the messages that carry data of
  the person, the name and the time of the ones that the person only sent, and until when
  each session of the plugin is valid. An erasure removes the sessions and the messages of
  the person that failed, and also the ones that ran: Action Scheduler keeps each one, with
  what it carries, for about a month. What will still run stays, and the answer says why.
  What to do: a message that carries data of a person, and not only ids, implements
  `PersonalMessageInterface` of the framework; without it only who sent it is found. If your
  eraser already covers the failure table, take that part out, or give your place the name
  `middag.messages`, so nothing is counted twice. A test that lists the exporters or the
  erasers has one or two more. After an erasure the person is still logged in to WordPress,
  and what your plugin kept in the session is gone.
- **The names `MIDDAGLIB_*` and `middaglib_*` are no longer read for a setting,** and nothing
  warns. `WpConfigResolver` has no default prefix, and takes two arguments.
  What to do: before the update, save each setting under the name of the component
  (`ACME_SHOP_*` or `acme_shop_*`), and give the two prefixes where you build or register
  the class. Look first at the test sites: one without `ACME_SHOP_MAIL_SAFE_ADDRESS` or
  `acme_shop_mail_safe_address` stops sending its e-mails.

### 2.0.0-rc.23

Needs `middag-io/framework` 2.0.0-rc.44. Read
[its guide](https://github.com/middag-io/middag-php-framework/blob/main/UPGRADING.md)
first: a text or a list that a DTO reads has a limit when nobody wrote one.

- **The log says once a key that has no translation,** for each version of the plugin and
  each language, also when a service asks the translator for it. Before, only the label
  of a field was told. A sentence used as the key is its own text, and is not told.
  Nothing to do.
- **The `doctor` says an unexpected error as the console does:** its type and the id of
  the request, and the detail is in the log under that id. Before, the report had the text
  of the error. What a check answers with `CheckResult::fail()` is shown as before. What
  to do: a check that throws to explain itself answers with `CheckResult::fail()`.
- **The settings of a plugin have the name of its component.** A plugin that gave no
  prefix read `MIDDAGLIB_*` and `middaglib_*`, the same names as every other plugin that
  gave none. The component `acme-shop` now reads `ACME_SHOP_*` and `acme_shop_*`. What
  is only under the old name still answers, so no site loses what it has saved, and the
  log has one `warning` a day for each setting, with the old and the new name. A variable
  goes on winning over an option, also an old variable over a new option: rename it on the
  server too. An empty new option counts: the old option does not come back. When two plugins have
  settings under the old names, both read the same value, as before, until each one has
  its own; do not remove an old one while another plugin still reads it.
  What to do: save the new options with the values of the old ones, change the option
  name of your settings screen and rename the variables of the server. A plugin that
  passes its own prefixes changes nothing. One that registers `WpConfigResolver` with no
  argument keeps the old names and the warning: take that registration out.
- **What the protected store wrote is compared with what was given, by default.** One
  that differs is a `ContentsChangedException`, and the file that was there stays. It
  costs one more read of each file. What to do: nothing. To turn it off, register
  `WpPrivateFilesystem` in `services()` with `compareAfterWrite: false`.
- **The protected store can write in a folder that accepts no new file.** It refuses,
  as before, and with `acceptNotWhole: true` it writes straight into the file that is
  there. A write that stops halfway then leaves half of the file. A new file is still
  refused there.
- **The uninstall takes the sessions too, and the version of the tables with the last
  table,** on every site of the network: only the ones of the plugin, some at a time. The
  tables of the plugin stay, as before, unless `onUninstall()` drops them, and while one
  is there its version stays, so a reinstall repeats no step over the data. What to do:
  nothing. Code in `onUninstall()` that deleted these rows can go.
- **The log of a plugin says when another version started,** once for each site: the line
  `version_started`, a `warning`, so the default log has it. The option
  `<component>_version_started` keeps the last one, and the uninstall takes it. Nothing
  to do.
- **Site Health tells the nginx rule of the container directory.** On nginx, a plugin
  whose container directory is inside what the web serves has a test there, with the
  `location` rule to copy. What to do: add the rule, or set
  `WpPluginOptions::$containerDirectory` to a directory outside. The rule and why are in
  [API-STABILITY.md](API-STABILITY.md#container-dump).
- **`clear()` of the cache reads no list of keys.** With no object cache on the site, it
  only changes the number that every key of the group has, as it did with one. The old
  entries are never read again, and WordPress removes them after they expire: 30 days at
  most for one with no lifetime. A cache of 100 entries cleared 50 times before the first
  one expires leaves about 10,000 small rows, which no page loads. What to do:
  give a lifetime to what you save, when the site has no object cache and you clear often.

### 2.0.0-rc.22

Needs `middag-io/framework` 2.0.0-rc.43. Read
[its guide](https://github.com/middag-io/middag-php-framework/blob/main/UPGRADING.md)
first.

- **A mail transport or an HTTP client that `$container->set()` gives ready stops the
  start of the plugin, and the error now says what to do.** The library puts its
  protection around `TransportInterface` and `HttpClientInterface`, which Symfony cannot do
  with a synthetic service: the plugin already did not start. In `services()`, register a
  definition with a class or with a factory in its place. The factory may return an object
  that already exists.
- **An e-mail after one that failed is sent.** WordPress keeps one SMTP connection for the
  process, and after a server that did not answer the next message failed too. The library
  now closes that connection after a message of its own that failed. Nothing to do. A
  message of the site itself, or of another plugin, that fails that way still costs the
  first one of the library after it: the library does not see that failure.

### 2.0.0-rc.21

Needs `middag-io/framework` 2.0.0-rc.42. Read
[its guide](https://github.com/middag-io/middag-php-framework/blob/main/UPGRADING.md)
first. An e-mail and a call to another system inside a transaction are refused in
WordPress too.

- **WordPress 7.2 is supported,** with 7.0 and 7.1. From 7.2 on, the filter of
  WordPress for a field of HTML takes a `<script>` out with its text; before, the
  text stayed.
- **Out of production the customers receive no e-mail.** Where WordPress says that
  the site is `local`, `development` or `staging` (`WP_ENVIRONMENT_TYPE`), every
  e-mail of the plugin goes to the address in its setting `mail_safe_address`, and to
  nobody else. Without that address nothing is sent, and the log has a `warning`. The
  administrator sees a notice. In production, and where nobody says the environment,
  nothing changes.
  What to do: give the address to the test sites, as the variable
  `ACME_MAIL_SAFE_ADDRESS` or the option `acme_mail_safe_address`, with the prefixes of
  your `WpConfigResolver`. A plugin that registered none reads
  `MIDDAGLIB_MAIL_SAFE_ADDRESS` and `middaglib_mail_safe_address`. Look at the site that is real and says `staging`: its
  customers no longer receive e-mails. The service `TransportInterface` is no longer an
  instance of the mail transport of WordPress, which is inside it and is internal: code that
  asks for that class, such as a test, asks for the interface.
- **A required column that is missing is refused,** as in the other databases. WordPress
  takes the strict mode off its connection, so the server saved an empty value, and only
  warned. The writes of the library now carry the strict mode themselves, each one alone.
  So these are refused too: a number out of the range of the column, a date that does not
  exist, a text where the column takes a number, a value that an `ENUM` does not have, and
  a text that would be cut. The error names the column, and never the value. Two more are
  refused in an `UPDATE` or an `INSERT ... SELECT`, and their error has only the number of
  the server: a column of text compared with a number (1292), and a division by zero (1365).
  The writes with the strict mode are the ones of the database adapter: `insert()`,
  `update()`, `execute()`, and what is built on them, such as the repositories. The failure
  table, the lock of an upgrade, `dbDelta()` and Action Scheduler keep the mode of the
  connection. That mode does not change, so WordPress, the other plugins and what your code
  sends straight through `$wpdb` stay as they were. With HyperDB or LudicrousDB on MySQL the
  library makes no write strict: see the README.
  What to do: say the value in the write, or give a default to the column. Send the value
  that a column of text is compared with as a text (`'5'`, and not `5`), and leave the rows
  with a zero out of a division (`NULLIF(n, 0)`).
- **`false` is saved as `0`** by `insert()` and `update()` of the database adapter, as
  `execute()` already did. It was an empty text, which a column of numbers now refuses.
  What to do: nothing for a column of numbers. In a column of text, look at the code that
  waits for an empty text, and send `''`.
- **A lost delivery is a failed attempt of its type.** A message whose process died, or
  ran past its time, had a count of its own: 6 runs, with waits of 1, 2, 4 minutes,
  whatever the transport said. Now the retry strategy of the transport counts it and
  says the wait, together with the failures of the handler, and after the last attempt
  the message goes to the failure table. `WpPluginOptions::$maxRedeliveries` holds only
  for what no strategy counts: a delivery that does not decode, or one that waited for a
  plugin that did not boot. With what a transport has by default, a message that is always
  lost runs 4 times, and it ran 6. On WP-Cron the wait is the one of the type, or 5 minutes
  when it is shorter.
  Only a delivery that began is an attempt: the library writes one line in the log of the
  action when it takes it. One that failed before that, because the plugin was inactive,
  goes back to the queue under `$maxRedeliveries`, also with `max_retries: 0`. The
  actions of the version before have no such line, so theirs count that way too.
  What to do: look at `max_retries` of a transport whose work may be lost often. With
  `0`, the first delivery that began and was lost goes to the failure table.
- **A message takes at most 7680 characters,** and it took 7936, because the count of the
  attempts travels with the copy. A larger one is refused when it is sent. One of 7681 to
  7936 characters that is in the queue already runs as before, and when it is lost it goes to
  the failure table, because its copy may not fit.
  What to do: put ids in the message, and not the data.
- **An upgrade that another request is running is told.** `WpSchemaUpgrader::run()`
  returned with no word when another one had the lock. It now throws
  `WpSchemaUpgradeRunningException` (code `migration_running`), and nothing was applied. A
  page still starts, with a `warning` in the log, at most one in each minute. The activation of the plugin fails, and
  works when it is tried again.
  What to do: a deploy that calls `run()` catches it and tries again.
- **The errors of the REST API have one form.** A refusal of the permission of a route
  answered `{code, message, data}`, and a controller `{success, error, message, request}`.
  Both now answer the second one. An error that WordPress itself writes on a route of the
  plugin, such as an expired nonce or a broken JSON, has the same fields, and keeps its
  `code` and `data` beside them, because the scripts of WordPress read them.
  `RestResponse::error()` and its short forms (`validationError()`, `notFound()` and the
  others) answer it too, and no longer `{success, data, meta, message, errors: {code, ...}}`.
  What to do: code of the browser that reads one of the old names reads the new one:

  | Before | Now |
  | --- | --- |
  | `code`, or `data.error`, of a refusal | `error` |
  | `errors.code` | `error` |
  | `errors.request`, `data.request` | `request` |
  | `errors.fields` | `errors`, by field |
  | `errors.detail` | `detail` |
  | `errors.<name>`, from the fourth argument of `error()` | `errors.<name>`, as before |

- **The message of a failure of the database no longer has the text of the server.** It is
  `wpdb query failed.` or `wpdb insert into [orders] failed.`. The number of the error is
  its code (`getCode()`). The cause (`getPrevious()`) has the same number and the names of
  the table, the column or the key, and no value of the row. It keeps only a sentence of the
  server that the library knows: any other one, such as one in another language or the text
  of a trigger, becomes `The database refused it, with the error 1644 (SQLSTATE 45000).`
  A repeated key is a `MiddagDuplicateRecordException`, and its cause has the number.
  What to do: code that looks for a text in the message catches
  `MiddagDuplicateRecordException`, or reads `getCode()`.
- **The console of the queue says the type of an unexpected error, and the log has the
  detail.** What a command says to the person, such as an id that does not exist, is shown
  as before. `MessengerConsole` takes a `LoggerInterface` as its second argument: code that
  builds it by hand passes one.
- **The failure table out of reach is an error.** `wp <root> failed show` said that nothing
  had failed, and ended with 0. It now ends with 1, and `WpFailureTransport` throws
  `WpTransportException`. A script that reads the code of the command learns it.
- **A cache server that is off is noticed.** An entry that could not be cleared was given as
  cleared, and came back with its old value. The pool now says that it failed, and the
  framework clears the entry when the server answers again, and stops asking it for a while.
  `deleteItem()`, `deleteItems()` and `clear()` answer `false` with the server off, and they
  answered `true`.
- **With no cache server, who waits for another request finds what it stored.** Each one that
  waited read the source again.
- **`WpPrivateFilesystem::write()` takes the SHA-256 that the sender said,** as
  `sha256:`, and refuses other contents with `DigestMismatchException`, before it writes.
- **A file that the disk gives back with other contents has its own error.**
  `WpPrivateFilesystem` with `compareAfterWrite` threw the same exception as for a full disk.
  It is now the framework's `ContentsChangedException` (code `contents_changed`). The
  temporary file that a process left when it died (`.wp-store-<16 letters and digits>.bin`)
  leaves after a day: one write in a hundred looks for them in its folder.
- **The eraser of WordPress counts what a place detached,** and says how many items end by
  themselves, and in how many days. The person who erases then reads that something stays:
  `items_retained` is `true` also for these.

### 2.0.0-rc.20

Needs `middag-io/framework` 2.0.0-rc.41. Read
[its guide](https://github.com/middag-io/middag-php-framework/blob/main/UPGRADING.md)
first, from the version that you have to this one: some entries ask for an
action before the update. What is there and is the same in WordPress is not
repeated here.

- **An interval changed in the code reaches an installed site.** `CronRegistrar`
  moves an event that is already scheduled to the interval that `addEvent()`
  names now, once, at the next boot. Before, the site kept the old one for
  ever. A recurrence that somebody changed on the site stays. The plugin
  writes the option `<component>_cron_events`, which holds what the code
  asked for. A site that ran an older release has no such option yet: there,
  an event on one of the plugin's own intervals follows the code.
- **The uninstall removes the events of `CronRegistrar`.** Before, an event
  of a plugin that did not call `unregister()` stayed in WP-Cron after the
  plugin was deleted. The schema version stays with the plugin's data, as
  before. Nothing to change in a plugin.
- **On a network, the uninstall goes on after a site that fails.** The failure
  is logged with the number of the site, and the next sites are cleaned.
  Before, an exception of `onUninstall()` stopped the uninstall, and the sites
  after it kept their tables and events. On a single install the exception
  still reaches WordPress.
- **A long schema upgrade no longer runs twice at the same time.** The lock
  of an upgrade could be taken after 120 seconds even while its request still
  ran, for example on an `ALTER TABLE` of a large table. The request now also
  holds a named lock of the database (`GET_LOCK()`), which the server frees
  when the request ends or dies: only an abandoned upgrade is taken over. The
  120 seconds are now the reserve: they decide alone, as before, on a database
  with no named locks (SQLite), on another node of a cluster, and after a
  dropped connection.
- **A failure table that could not be created is an error.** `dbDelta()`
  reports no failure, so the schema version was stored without the table, and
  the failed messages of the plugin were lost. The activation or the boot now
  fails with the text of the database, the version is not stored, and the next
  request tries again.
  What to do: when the activation fails, give the database user the right to
  create tables.
- **The login brings the user back to the page that was asked.** A page that
  needs a login sent the visitor to `wp-login.php` with no return address, so
  the visitor ended in the admin. `WpAuthenticator::loginPath()` now carries
  the path and query of the request. A plugin that builds `WpAuthenticator` by
  hand passes its `RequestStack` as the third argument to get the same.
- **A plugin with no settings name of its own is told in the log.** With the
  default `WpConfigResolver`, a plugin reads `MIDDAGLIB_*` and `middaglib_*`,
  the same names as every other plugin that gave none. The default stays, and
  the kernel now writes one `warning` per build of the container. To name
  yours, register `ConfigResolverInterface` as `WpConfigResolver` with
  `['ACME_', 'acme_']` in `services()`, and move the stored options to the new
  names.
- **Work for after the commit.** `WpTransactionManager::afterCommit(callable
  $work)` runs the work after the outermost commit, also when another plugin
  opened that transaction, or now when none is open. A rollback drops the work
  of the part it undoes, and a work that fails is told in the log and undoes
  nothing. The constructor takes a `LoggerInterface` as its second argument:
  a plugin that builds the class by hand passes its own.
  While a plugin on the site still bundles an older copy of this package and
  that copy opened the transaction, the work does not run and the log says so:
  update every plugin of the site. A transaction opened straight through
  `$wpdb`, past the adapter, is not seen.
- **A setting says where its value came from.** `WpConfigResolver::origin()`
  names the variable or the option that answered, and which other source also
  had a value, and never the value itself.
- **A setting may accept a blank.** `get()` has a fourth argument,
  `$allowEmpty`, and `origin()` a third one. Without it a blank value goes to the next source and then to
  the default, as before. With it, a variable or an option saved as blank is
  the answer. A class of yours that implements `ConfigResolverInterface` adds
  the argument and the method.
- **One call ends every login of a person.**
  `WpAuthenticator::endAllSessions($userId, $keepCurrent)` ends the WordPress
  sessions of the person on every device, for example when an account is
  blocked. With `keepCurrent: true` the login that asks stays, only when it is
  of that same person. Application passwords are not sessions and stay.
- **A date and time that a person types is read in the time zone of the
  site.** `WpBootstrap` now binds it. Before, a value
  with no offset (`2026-12-11T10:00`) and a calendar date were read in UTC
  unless the plugin bound that zone itself. Dates already stored do not
  change. A plugin that sends an offset changes nothing. To keep UTC, bind
  `InputTimeZoneProviderInterface` to the framework's
  `UtcInputTimeZoneProvider` in `services()`.
- **A mail that fails leaves no address in the log.** The text of the
  exception of the mail transport no longer has an address, a display name or
  the subject, also when WordPress repeats them in its own error. It says how
  many recipients the message had and what went wrong. What to do: code that read
  an address from that text reads the lists of the exception, `refused` and
  `unknown`: see "The sending of an e-mail says who was refused".
- **Who acts in the name of another.** `WpUserContext::getImpersonation()`
  answers null: WordPress has no "act as another user". A class of yours
  that implements `UserContextResolverInterface` adds the method.
- **Work in the queue can ask for more time.** The five minutes after which a message is delivered again do not change. A receiver of this library now answers Symfony's `Worker::keepalive($seconds)`: on Action Scheduler, on WP-Cron and in a retry from the failure table, the message is not delivered again for at least that long from now. A shorter request changes nothing. **It is not a promise of one process at a time:** work that goes past the time it asked for can still run twice, and when the process dies the message waits for that time before it runs again. The time limit of PHP is not changed.
- **A type of message can say that a lost delivery waits for a person.** With `#[Delivery(onLost: OnLost::Hold)]` on its class, a message whose process died, or that went past its time, goes to the failure table and is not run again by itself. The table then says "the work may have run": look before you repeat it with `messenger:failed:retry`. A message that failed before it ran, because the plugin was inactive or did not boot, is held too. **A type that declares nothing runs again, as before,** and the log now has one warning for each such type in each process. Declare `OnLost::Repeat` to end the warning. For a type of another package, declare it in the `delivery` of your `MessengerOptions`.
- **Work in the queue has a total time,** 3 days from its first dispatch, or the `deadlineSeconds` that its type declares. Past it, the message does not start and goes to the failure table, where `messenger:failed:retry` runs it. A message already in the queue counts from its first reading.
  What to do: a type that may take longer declares its own `deadlineSeconds`.
- **A message sent by a person who acted as another, within a limit, does not run.** WordPress cannot rebuild such a limit, so the message goes to the failure table.
  What to do: look at the failure table, and send the work again as yourself.
- **A failed message waits longer before each new attempt:** 30 seconds, 2 minutes and 10 minutes, each with a random part. It was 1, 2 and 4 seconds, and Action Scheduler looks at its queue once a minute, so the attempts were not so close as that. A transport that names `delay`, `multiplier` or `max_delay` in its `retryStrategy` does not change. What to do: nothing; to keep the old waits, name them: `retryStrategy: ['delay' => 1000, 'multiplier' => 2]`.
- **A schedule has one run at a time.** When the time of a recurring command comes and the run before it did not end, the new one is skipped, with a warning in the log, and does not wait in line. The turn is a lock of the database that the server frees when the process dies. It covers a command that runs in the tick; one that the routing sends to a queue leaves the turn when it is sent. A command that you want to run over itself needs its own way to do it, such as one message for each part of the work.
- **The console of the queue answers with one code for each result:** 0 it worked, 1 it ran and failed, 2 the call is wrong, 3 it was refused. `MessengerConsole::run()` no longer throws: the reason goes to the error output, with only what looks like a secret hidden. **`failed retry` and `failed remove` with nobody at the terminal need `--force`.** Without it they answer 3 and do nothing; before, `-n` counted as a yes for `retry`. What to do:
  - A scheduled script that calls them adds `--force`, and one that reads the code learns 2 and 3: with 3 nothing was done.
  - Code that caught the exception of `run()` reads the code.
  - Code that builds `MessengerConsole` by hand takes the service of the container: its constructor changed.
- **A file is no longer written over another in silence.**
  `WpPrivateFilesystem::write()` refuses a path that already has a file, also
  with the same content, with the framework's `MiddagConflictException`
  (409). A write that is meant to replace passes `replace: true`, which is the
  behaviour of before. Look for a job or a hook that may run twice and writes
  the same file. The refusal is made by the disk, with a hard link, so of two
  requests at the same instant one is kept. **On a host with `link()` disabled
  or on a disk with no hard links, a write that does not ask to replace is
  refused** with `UnsafeStoreException`. To accept that two such writes may
  lose one, register the store in `services()` with `acceptNotInOneStep: true`;
  a path seen as taken is still refused.
- **A file of the protected store can be read in pieces.**
  `WpPrivateFilesystem::open()` gives the size and the content in pieces of at
  most 1 MiB, whole or from one byte to another, under the rules of `read()`.
- **A repeated key has its own error.** A write that repeats a primary or a
  unique key raises the framework's `MiddagDuplicateRecordException`, whose
  message has no text of the database. `WordPressDatabaseException` is its
  `previous`. Code that caught `WordPressDatabaseException` and read
  "Duplicate entry" catches the new class.
- **`WordPressDatabaseException` extends the framework's
  `MiddagPersistenceException`,** and no longer `WordPressAdapterException`.
  Code that works on every host now catches one class. Code that caught
  `WordPressAdapterException` to get a database failure catches
  `MiddagPersistenceException`.
- **The first failure ends the whole transaction of the plugin.** When a part
  of a transaction fails, or the database refuses a statement in it, a repeated
  key included, and the code catches the failure, nothing of that
  transaction is saved, and the outer `executeAtomic()` throws that first
  failure (`executeGraceful()` returns it). An exception that the outer code
  throws by itself reaches the caller as it is. Before, the outer part went on and
  saved the rest. Review each `try` around an inner `executeAtomic()` or
  `WpdbConnectionAdapter::transaction()`: do the work that may fail before the
  transaction or in `afterCommit()`. A failure of another plugin that runs
  inside yours still undoes only the work of that plugin.
- **A recurring command run by hand respects the run of the schedule.** The
  WP-CLI command `recurring run` and the tick ask the same lock: over a run
  that did not end, the command does nothing and answers 3. The log says who
  asked: `--by=<text>`, else the number of the WordPress user, else the system
  account. A command declared more than once is named with its id, and the
  error lists the ids. `WpRecurringScheduler` is internal: a plugin
  that built it by hand leaves it to the library.
- **A retry that fails for good keeps the failed message.** Before, a message
  retried from the failure table that failed with an unrecoverable error was
  deleted. It now stays until somebody removes it, with `wp <root> failed remove
  <id>`, so the retention of the table that your plugin sets covers it too. It has another id, `show` lists
  it when its wait ends, and the command ends with 1.
- **A capability that no map declares is found before the page is asked.** In
  the `local`, `development` and `test` environments the boot fails when a route
  requires a key that is not in the plugin's `WpCapabilityMap`, and names the
  route. In production only that page is refused, as before. Correct the key or
  add it to the map.
- **One id follows the request.** The answer has `X-Request-Id`, and the same
  id is in the log, in the messages the request sends, also while the queue runs
  them, and in the calls of the plugin's HTTP client. An id that comes with the
  request is ignored. Each line of the log ends with one more field, `_trace`,
  with the id, the version of the plugin, the environment and the name of the
  event. A logger of yours bound as `LoggerInterface` receives the field too. A
  tool or a test that compares a whole line sees one more field.
- **The HTTP client of the plugin only calls `https://`,** in development too,
  on the first request and on a redirect. No option allows `http://`. A service
  with a certificate of its own is reached with the `https_ssl_verify` filter
  of WordPress, which gives the file of the authority. A proxy that speaks
  plain HTTP (`WP_PROXY_HOST`) keeps working.
- **A key or a signature does not follow a redirect to another address.** Only
  the headers that describe the content do. A call that needs a key on another
  host calls that host.
- **Every call has a limit of time and of size.** One that says no time of its
  own ends after 30 seconds in total, besides the 5 seconds of silence of
  WordPress, and an answer of more than 10 MB is refused. Say more in the
  request: `max_duration`, `timeout` and `extra.max_bytes`.
- **A write with no answer is "nobody knows".** The exception is the same, and
  `UnknownOutcomeException::isCauseOf()` of the framework is true. Ask the other
  system before you repeat.
- **The sending of an e-mail says who was refused.** The exception is the
  framework's `RefusedRecipientsException`. `refused` has the recipients that
  the error of `wp_mail()` names, which is all that WordPress says, and
  `unknown` has the others, who may have received it. It has the interface
  `TransportExceptionInterface` of Symfony Mailer, and not the class
  `TransportException`: catch the interface.
- **The line of the log says who acted:** the number of the WordPress user, as
  `actorId` in the field `_trace`, also in the work of a message. Review for how
  long the log is kept.
- **A recurring command with a wrong name ends with 2,** and no longer with 1.
  What to do: a script that compares the code expects 2.
- **A site marked as `staging` is not the production.** The framework's
  `Environment::isProduction()` answers false there, and `isStaging()` true.
  What is loaded does not change.
  What to do: review the code that asks `isProduction()`, such as one that sends
  or charges for real.
- **Events that call each other stop at 16,** with a warning in the log. The
  dispatcher that your code receives by its interface has this limit, and is no
  longer the same object as the service `event_dispatcher`. What to do: when the
  warning shows, look for a listener that dispatches the event that called it, or
  two that call each other.
- **The errors of `RestResponse` have the names of the framework,** all at once.
  The constants `ERR_*` keep their names, and their values change. A program
  that reads `errors.code` compares with the new one:

  | Constant | Old name | New name | Status |
  | --- | --- | --- | --- |
  | `ERR_VALIDATION` | `VALIDATION_ERROR` | `validation_failed` | 422 |
  | `ERR_AUTHENTICATION` | `AUTHENTICATION_ERROR` | `unauthorized` | 401 |
  | `ERR_AUTHORIZATION` | `AUTHORIZATION_ERROR` | `forbidden` | 403 |
  | `ERR_NOT_FOUND` | `NOT_FOUND` | `not_found` | 404 |
  | `ERR_CONFLICT` | `CONFLICT` | `conflict` | 409 |
  | `ERR_RATE_LIMIT` | `RATE_LIMIT` | `rate_limited` | 429 |
  | `ERR_INTERNAL` | `INTERNAL_ERROR` | `server_error` | 500 |

- **Every error says the id of the request,** in the header `X-Request-Id` and in
  the body, whoever wrote it: in `errors.request` of `RestResponse` (in
  `request` since 2.0.0-rc.21), in
  `data.request` of what the REST API of WordPress refuses, in `request` of the
  other JSON errors, and under the message of an error page. The log of the plugin
  has the same id. A test that compares the whole error sees one more field.
- **A `|` inside a text is written as `\x7C` in a line of the log,** and as
  `\u007C` in the context, which still reads back as it was. What to do:
  nothing to split a line at ` | `; to search the log for a text with a `|`,
  search for the new form.
- **`UserMeta::getAll()` leaves out more of what WordPress keeps for itself:**
  `session_tokens`, `community-events-location`, and the keys that end with
  `_capabilities` or `_user_level`. Read one of them by its name with `get()`.
- **A password field of a settings page no longer shows what is stored.** The
  control is empty; saved blank, it keeps the stored value, and a box beside
  it, shown only when something is stored, removes it. The field is posted as
  `<name>[typed]` and `<name>[remove]`, so a script or a style that looks for
  `name="<name>"` looks for the `id`, which did not change. The sanitizer of
  the field still gets only the typed text. A plugin that prints the field with
  `FieldRenderer` and registers the option by itself passes
  `Field::resolveSanitizer()` as the `sanitize_callback`.
- **A REST request sent as `POST`, `PUT`, `PATCH` or `DELETE` is a write,
  whatever method its override names,** for the check of the nonce and in the
  controller. What to do: send `X-WP-Nonce`; a client that only reads may send
  a real `GET`. An application password and a confirmed bearer token need no
  nonce.
- **The privacy tool of WordPress reaches what the modules declare.** A class
  that implements the framework's `PersonalDataPlaceInterface` says one place
  where a module keeps data of a person. Each one is now an exporter and an
  eraser of the tool, with no code in the plugin. The place is asked by the id
  of the account of the request. A place that fails stops the request with
  an error, so it never looks complete. The export of WordPress carries only
  text: a place that gives a file is an error too, and needs a provider of
  yours with a link. The providers that you register in `PrivacyRegistrar` go
  on as they are. A plugin that does not start answers an error to the tool
  too. A module that is switched off is not reached, and its data stays: turn
  it on before you answer a request.
- **A module of another plugin that fails no longer stops yours.** A module of
  your plugin that throws in `register()` or `boot()` still stops it. One whose
  class is in the folder of another plugin is left out, with the ones that need
  it and with the hooks it had already added from its folder, and a `critical`
  line names it. The folder decides: when two plugins bring the same library
  without renaming its classes, PHP loads the copy of the first one, and a module
  of that library counts as of another plugin in the second. What to do: rename
  the classes of the libraries that your plugin brings. To choose another rule,
  register a `BootFailurePolicyInterface` in `services()`:
  `BootIsolateFailurePolicy` with a logger and `isolateOurs: true` keeps the
  plugin up in every case.
- **The start tells every error at once.** With more than one problem, the
  message of the boot failure lists all of them, the ones of this library too.
  A test that reads the whole message of a kernel with two problems sees more
  lines. The boot that compiles also writes one line with the classes that
  production leaves out by `#[When]` or `#[WhenNot]`.
- **A line written before the container hides secrets too.** The line of a boot
  that failed, of an activation or of an uninstall hides what the framework and
  this library hide by themselves. The names that your plugin adds to the filter
  are in its container, so they are not known there. Nothing to do.
- **The cache keeps nothing of a transaction that may be undone.** Inside
  `executeAtomic()`, also of another plugin, `cache.app` and `AreaCache` compute
  the value and do not store it, and what the code forgets is forgotten again
  after the commit. Before, a value computed in a transaction that was undone
  stayed. A transaction opened straight through `$wpdb` is not seen. What to do:
  nothing; a value read often inside a transaction is computed each time.
- **An hour of a recurring command follows the zone that you say.** A
  `#[RecurringCommand]` cron with a `timezone` other than UTC stopped the boot.
  It now runs at that hour there, also when the clock of the place changes.
  `scheduleTimezone` of `WpPluginOptions` is the zone of the ones that name none.
  What to do: nothing to keep UTC; the zone of the site is never used by itself.
- **A new recurring command leaves the others as they are.** Before, any change in
  the list wrote every schedule again, and a time that somebody had changed on the
  site was lost. Now only what is new, or was removed, is written.
- **`doctor` answers 2 to a wrong call.** An unknown option, format or argument
  ended with 1, the code of a broken package. What to do: a script that reads the
  code accepts 2 as an error of the call.
- **No route of the plugin answers `?_jsonp=`.** WordPress puts the answer inside
  a function that the caller names, and a page of any other site could load it,
  past the `#[Cors]` of the route. The answer is now 400. The routes of WordPress
  and of the other plugins do not change. What to do: a page that read your route
  that way calls it with `fetch()`, and the route names the site in `#[Cors]`.
- **`#[Cors]` that names no site opens the route to none.** It opened it to every
  site. What to do: look for `#[Cors` without `origins` and name the sites, or
  write `origins: ['*']` when any site may read the route.
- **`#[Cors]` of a parent class, of a method that yours writes again, or of a
  trait holds on a route too,** as on the other hosts. It was not read, and the
  route was closed. What to do: look at the controllers that extend one with
  `#[Cors]`, and write their own `#[Cors]` when it has to differ.
- **A command turns on the detailed log of one part.** `wp <root> log debug orders
  --minutes=30` writes the `debug` lines of the module `orders` for up to 60
  minutes, and `--off` ends it before. A part is the module of a channel of the
  framework's `LoggerFactory` that has the plugin's `DebugSwitch`; the default
  logger still follows `WP_DEBUG`. What to do, to use it: register the factory in
  the plugin's `services()`, since the default one of the container is disabled and
  writes nothing (the command says so). Autowiring gives it the `DebugSwitch`, as
  `$debug`, and the plugin's `SecretRedactorInterface`, as `$redactor`:

  ```php
  $builder->register(LoggerFactory::class, LoggerFactory::class)
      ->setAutowired(true)
      ->setArgument('$basePath', '/srv/acme/log'); // a directory that no URL reaches
  ```

  A process that is already running may see it only in its next start.
- **An unexpected error reaches the `ErrorReporterInterface` that you bind,** once,
  with what looks like a secret hidden: the one of a request that was answered
  with 500 or more, of a queued work or of a recurring command that failed for
  good, and of a command of `wp <root>`. See the guide of the framework for what
  the tool receives. A plugin that does not start has no container, so that one
  is only in the log. What to do: when your own code also tells the tool, remove
  yours, or each error arrives twice.
- **The commands of `wp <root>` send the events of Symfony's console** to the
  listeners of the plugin (`console.command`, `console.error`,
  `console.terminate`). What to do: nothing, or look at a listener of yours that
  did not run before.
- **The log says which modules are off, and why.** The start that compiles the
  container writes one `warning` with the name and the reason of each one. What to
  do: say the reason in the module, with `whyDisabled(): string`. Do not put a
  secret or the value of a setting there.
- **The protected store can compare what it wrote.** `compareAfterWrite: true` of
  `WpPrivateFilesystem` reads each file back, and fails the write when it differs
  from what was given. It is off by default.
- **With `WP_DEBUG`, a filter of the plugin that returns nothing gives a warning,**
  once, with the name of the callback. The value does not change. Look for a
  forgotten `return`.

### The failure transport of a host transport (2.0.0-rc.16)

- `WpMessengerPass` accepts as the failure transport of a
  `wp-action-scheduler://` transport any transport whose factory implements
  the framework's
  `Middag\Framework\Bus\Transport\DurableFailureTransportFactoryInterface`,
  not only `wp-failure://`. A plugin on the table changes nothing.
- The error for a failure transport that is not durable now reads "is
  <scheme>, not a durable failure transport" and names the durable schemes
  of the container.
- The factory of the library, which is internal, implements the contract, and
  `WpFailureTransport` implements `MessageCountAwareInterface`.
- Requires `middag-io/framework` with the durable failure transport
  contract.

## From 2.0.0

Each MAJOR release after `2.0.0` adds an entry here: what changed in the
`@api` surface and what a consumer does about it, with the old and the new
symbol. A change that can be deprecated first is announced in a MINOR, as
[`API-STABILITY.md`](API-STABILITY.md) states.

No entries yet.
