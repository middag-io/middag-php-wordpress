# Changelog

## [2.0.0-rc.29](https://github.com/middag-io/middag-php-wordpress/compare/v2.0.0-rc.28...v2.0.0-rc.29) (2027-01-01)


### Bug Fixes

* **session:** delete the record of the visitor at a login ([d2c99f2](https://github.com/middag-io/middag-php-wordpress/commit/d2c99f27d76ee1f48676c66b993dd797e4608496))
* **session:** delete the record of the visitor at a login ([062c67b](https://github.com/middag-io/middag-php-wordpress/commit/062c67b153b970d8378a1b968594734418a5bbd2))


### Documentation

* the runner of the queue may wait for an open transaction ([61cc93c](https://github.com/middag-io/middag-php-wordpress/commit/61cc93cfab2f575fd8efad405930984edf204297))
* the runner of the queue may wait for an open transaction, and what was only read about split databases ([a400ba3](https://github.com/middag-io/middag-php-wordpress/commit/a400ba3687867107ff6137d29adb3d7b2435591b))

## [2.0.0-rc.28](https://github.com/middag-io/middag-php-wordpress/compare/v2.0.0-rc.27...v2.0.0-rc.28) (2027-01-01)


### ⚠ BREAKING CHANGES

* **database:** inside a transaction of other code, ours is a part of it
* **database:** a change of the tables waits for the end of the open transaction
* **database:** the plugins of a site share one transaction state, and tell each other its ends

### Features

* **database:** a change of the tables waits for the end of the open transaction ([90d81ed](https://github.com/middag-io/middag-php-wordpress/commit/90d81ed4c39bf019d00648d175503d89c84f1899))
* **database:** inside a transaction of other code, ours is a part of it ([4aea035](https://github.com/middag-io/middag-php-wordpress/commit/4aea035161412384544cd2f48937d4f636764acb))
* **database:** the plugins of a site share one transaction state, and tell each other its ends ([793809f](https://github.com/middag-io/middag-php-wordpress/commit/793809f5f1cf57c3979eb7da3bf97686bf4841f5))


### Bug Fixes

* **cache:** a clearing outside any transaction() is done again after the transaction of other code ([cb15c25](https://github.com/middag-io/middag-php-wordpress/commit/cb15c2503e6373595259b3ca9279cd137ae3953a))
* **cache:** a clearing that the database refused answers false, with the cause in the log ([433aa32](https://github.com/middag-io/middag-php-wordpress/commit/433aa321a0a741cbff8c189b849f814d0f7fd977))
* **cache:** a database that takes no write at all pauses the cache ([1c17449](https://github.com/middag-io/middag-php-wordpress/commit/1c1744923d244122a3d71b7d96654a6edf671192))
* **cache:** a row that the database holds stops the clearing of no other entry ([483cd1a](https://github.com/middag-io/middag-php-wordpress/commit/483cd1a235c2551367ab08484f0101fab719b68a))
* **cache:** what was cleared inside a transaction of other code is cleared once more after it ([91cfdf7](https://github.com/middag-io/middag-php-wordpress/commit/91cfdf7e9b03beac1d972b324321e43aad420d51))
* **database:** a refused write after the end says that part may be saved ([b6f76e3](https://github.com/middag-io/middag-php-wordpress/commit/b6f76e39a91120ebd84f6b567f345411b50275b8))
* **database:** a transaction that the server ended is never silent when the work fails ([9a6a1a9](https://github.com/middag-io/middag-php-wordpress/commit/9a6a1a9f8c04d3b159ec43015048fd42717a9a55))
* **database:** afterCommit() sees a transaction that other code opened ([cb492be](https://github.com/middag-io/middag-php-wordpress/commit/cb492bec6de0591754067f5a2fc39b67f4246185))
* **database:** the question about a transaction leaves no error behind ([ec4f31e](https://github.com/middag-io/middag-php-wordpress/commit/ec4f31e827ef3dd9f1f1f44abe84c1577f3079db))
* **runtime:** of two formats of the transactions one is always told, also before anybody saves ([6391641](https://github.com/middag-io/middag-php-wordpress/commit/6391641d8750675ef0da7efb618742aa4f6d77ae))
* **schema:** a plugin with a failure table is activated inside WP_UnitTestCase ([9f9635c](https://github.com/middag-io/middag-php-wordpress/commit/9f9635c504afe457307b3997880d951f3986594a))
* **session:** a change that no record took leaves the visitor with the session of before ([9abd5c4](https://github.com/middag-io/middag-php-wordpress/commit/9abd5c4917088e2e6d1cb7a2ab3dbdea9897cc81))
* **session:** a session that the database refused goes to the log, and the visitor goes on with another record ([0dc0ca0](https://github.com/middag-io/middag-php-wordpress/commit/0dc0ca047f13af766eeaa5af6174517620002b05))


### Documentation

* a transaction that other code opened, and a test of the question to the server ([ae36285](https://github.com/middag-io/middag-php-wordpress/commit/ae362856c080fe4b32ba4b8297ad8f39dd26d562))
* **cache:** what a worker that only reads, and the first reading after a pause, do ([adca44e](https://github.com/middag-io/middag-php-wordpress/commit/adca44e42ac3d93184a1cb710179106bda1cc702))
* **session:** what a visitor loses when the other record is refused too ([6cfd877](https://github.com/middag-io/middag-php-wordpress/commit/6cfd877ddf3ca79605bd9fd519f66fc2620cb739))
* the plugins of a site must be updated in the same window ([1eb1307](https://github.com/middag-io/middag-php-wordpress/commit/1eb1307968e9978dd1e433a5348bc8da4b0e713e))
* the shared state of the transactions, and what waits for the end of one ([4a9ac88](https://github.com/middag-io/middag-php-wordpress/commit/4a9ac88e526e55ad451f86e24d1e53a75eb196cc))
* who is refused on a page of the administration ([b3e6141](https://github.com/middag-io/middag-php-wordpress/commit/b3e61416ae20951995529dde10f87665eca887b3))

## [2.0.0-rc.27](https://github.com/middag-io/middag-php-wordpress/compare/v2.0.0-rc.26...v2.0.0-rc.27) (2026-12-31)


### ⚠ BREAKING CHANGES

* need the framework 2.0.0-rc.49
* **schema:** dropIndex needs the columns, and refuses the ones of another index
* **runtime:** keep the slug of a plugin in one place
* **schema:** refuse a key that names its fields in columns
* **inertia:** write the first page where the client 3 reads it

### Features

* need the framework 2.0.0-rc.49 ([ceb04c9](https://github.com/middag-io/middag-php-wordpress/commit/ceb04c9d9483db808232a047124f73f8a0a9aac9))
* **schema:** dropIndex needs the columns, and refuses the ones of another index ([5447853](https://github.com/middag-io/middag-php-wordpress/commit/544785318bc898ce1ead5d446432dadd7172dceb))


### Bug Fixes

* **http:** say that a form is too large, and not that its token is missing ([e59a10b](https://github.com/middag-io/middag-php-wordpress/commit/e59a10b8e266be36d845bca3ffbb433271591039))
* **inertia:** write the first page where the client 3 reads it ([c0cb9dc](https://github.com/middag-io/middag-php-wordpress/commit/c0cb9dce09b669a1a1f858f7fae4ce410d3b1593))
* **logging:** say what to do when the logger is given after the start ([5841bc3](https://github.com/middag-io/middag-php-wordpress/commit/5841bc32921d3e764b61c290b520c6a441a90ab8))
* **runtime:** give a plugin the slug that names its folders ([5e8f1cf](https://github.com/middag-io/middag-php-wordpress/commit/5e8f1cf68faa5b3eead8cc32fb5e81cab7434094))
* **schema:** refuse a key that names its fields in columns ([7a7f963](https://github.com/middag-io/middag-php-wordpress/commit/7a7f963d77975cb8b318e85b2670494521ec68df))


### Refactoring

* **runtime:** keep the slug of a plugin in one place ([2ba98f2](https://github.com/middag-io/middag-php-wordpress/commit/2ba98f22d3e1636599620a5d5236c1896f5f3446))


### Documentation

* **cron:** say why an event may not be in the option ([22a064c](https://github.com/middag-io/middag-php-wordpress/commit/22a064c76102b55bd5799039abc8d0e0b0c99773))
* **stability:** say which types are public and which are internal ([5761ea6](https://github.com/middag-io/middag-php-wordpress/commit/5761ea61ddb570d12534dfa0dc1e5037639dd74b))
* **stability:** show the first page, and what -vv writes ([bbc6b07](https://github.com/middag-io/middag-php-wordpress/commit/bbc6b072715faf9e186df738d41894ffd0f5f132))

## [2.0.0-rc.26](https://github.com/middag-io/middag-php-wordpress/compare/v2.0.0-rc.25...v2.0.0-rc.26) (2026-12-30)


### Features

* **http:** need the framework 2.0.0-rc.48 ([3df94b5](https://github.com/middag-io/middag-php-wordpress/commit/3df94b59f983866118055d9fab4b86729005b0e0))
* **http:** need the framework that keeps a notice for the page that shows it ([7839b54](https://github.com/middag-io/middag-php-wordpress/commit/7839b54610721a84de73695ae29f85c441c17c06))


### Bug Fixes

* **mail:** use our own text when wp_mail() does not send ([dd52d7d](https://github.com/middag-io/middag-php-wordpress/commit/dd52d7dd3a5c032735389257e7ce5f7ef0f87992))


### Refactoring

* **http:** leave the waiting notices to the framework ([0523784](https://github.com/middag-io/middag-php-wordpress/commit/05237849ae479cc685053af4f1533798eb867619))

## [2.0.0-rc.25](https://github.com/middag-io/middag-php-wordpress/compare/v2.0.0-rc.24...v2.0.0-rc.25) (2026-12-30)


### Features

* **bus:** need the framework that keeps the turn of a queued run ([ee671a5](https://github.com/middag-io/middag-php-wordpress/commit/ee671a5a20b896830607493f1f37b8e63923f0a7))
* **bus:** one run at a time for a recurring command in a queue ([107325e](https://github.com/middag-io/middag-php-wordpress/commit/107325e73919e134c88a2cba17c90d6f819138e1))
* **http:** need the framework 2.0.0-rc.47 and take the cases 0.2.0 ([7592113](https://github.com/middag-io/middag-php-wordpress/commit/75921136c2d2a9395bef990cf03820635d423df5))
* **http:** need the framework that opens another site with a full page visit ([643b547](https://github.com/middag-io/middag-php-wordpress/commit/643b547c7757cec8917ddf2ffcb9fd703ea8c7d8))


### Bug Fixes

* **bus:** keep what another visit scheduled on WP-Cron, and run a message once at a time ([b0e95e8](https://github.com/middag-io/middag-php-wordpress/commit/b0e95e858dec27d0325f0a51adcb51868ab711d1))
* **http:** keep the waiting notices when the browser is sent to a full visit ([ec3c198](https://github.com/middag-io/middag-php-wordpress/commit/ec3c198d129043c5d5c915049c24995967715aac))
* **privacy:** keep a message whose delivery was lost, and say in words why one stays ([e07984d](https://github.com/middag-io/middag-php-wordpress/commit/e07984d7cb5299a01a9c23ee0f2469ec19df73e6))
* **support:** read only the events again before each write of them ([03682cd](https://github.com/middag-io/middag-php-wordpress/commit/03682cd51923e5ce99382d3bfd02a56595ed66ae))


### Refactoring

* **privacy:** read the headers of a stored message as they are ([a5143a5](https://github.com/middag-io/middag-php-wordpress/commit/a5143a51d47885a725665ef297cefa4c5584985b))


### Documentation

* **http:** wrap a comment ([68b0fd0](https://github.com/middag-io/middag-php-wordpress/commit/68b0fd059d0f65c5142dd33a47ce9ffdcedea58b))

## [2.0.0-rc.24](https://github.com/middag-io/middag-php-wordpress/compare/v2.0.0-rc.23...v2.0.0-rc.24) (2026-12-30)


### ⚠ BREAKING CHANGES

* **config:** a setting under MIDDAGLIB_* or middaglib_* is not read any more. Save it under the name of the component. WpConfigResolver has no default prefix and takes two arguments.

### Features

* **privacy:** need the framework that reads the stored messages ([6ba1f3a](https://github.com/middag-io/middag-php-wordpress/commit/6ba1f3a4619d512fa6b31cbb9b4ccd1443239ce9))
* **privacy:** put the stored messages and the sessions in the privacy tool of WordPress ([c9167d1](https://github.com/middag-io/middag-php-wordpress/commit/c9167d1aa39b4040bb0bfa567794467bf96622b8))
* **privacy:** put the stored messages in the privacy tool of the host ([25b6480](https://github.com/middag-io/middag-php-wordpress/commit/25b6480b7245af85e75d1a97a4421e05b9357d67))


### Bug Fixes

* **config:** read only the settings under the names of the plugin ([d5d93e3](https://github.com/middag-io/middag-php-wordpress/commit/d5d93e3c7e6201c3926373465b67ec4e4481291a))

## [2.0.0-rc.23](https://github.com/middag-io/middag-php-wordpress/compare/v2.0.0-rc.22...v2.0.0-rc.23) (2026-12-30)


### ⚠ BREAKING CHANGES

* **config:** name the settings of a plugin after its component

### Features

* **config:** name the settings of a plugin after its component ([bf30e77](https://github.com/middag-io/middag-php-wordpress/commit/bf30e77178db05b2263cccde5c102e9ccd7bcb88))
* **filesystem:** compare what was written, and let the plugin accept a write in place ([a122181](https://github.com/middag-io/middag-php-wordpress/commit/a1221816137c4e58ec1fd88b41e751ae87c914d0))
* **logging:** say when another version of the plugin started ([6e91f4c](https://github.com/middag-io/middag-php-wordpress/commit/6e91f4c93c99c8ca060810e157f159a9b7521134))
* **runtime:** take the version of the tables and the sessions on uninstall ([d37d031](https://github.com/middag-io/middag-php-wordpress/commit/d37d0315ac728f5227fec6055f063e3c47c11424))
* **runtime:** tell in Site Health the nginx rule of the container directory ([7799ec3](https://github.com/middag-io/middag-php-wordpress/commit/7799ec343816eec44326a66baf77e15b1fd051c5))
* **translation:** say in the log a key that no language has ([18ea3b5](https://github.com/middag-io/middag-php-wordpress/commit/18ea3b5939772fbc7a5b9247d5995abdc31aec0c))


### Bug Fixes

* **config:** let an old variable of the server win over a new option ([b97f6fd](https://github.com/middag-io/middag-php-wordpress/commit/b97f6fd38de8dd8d86e6190b791a09163161114c))
* **diagnostics:** say an unexpected error of the doctor as the console does ([c9fc228](https://github.com/middag-io/middag-php-wordpress/commit/c9fc228ed20cae261e0e1512c77c876d06931cc1))
* **logging:** write a value that is not a number with no warning of PHP 8.5 ([2fa577c](https://github.com/middag-io/middag-php-wordpress/commit/2fa577c4918835fecacff1396c5d2d368b5f289e))
* **runtime:** keep the version of the tables while one is left ([e56b77c](https://github.com/middag-io/middag-php-wordpress/commit/e56b77c6c66d1c7d3e361051989dac137d01bb49))


### Performance

* **cache:** clear without a list of the keys ([e0d9cb5](https://github.com/middag-io/middag-php-wordpress/commit/e0d9cb5b5158a5921f255250d44fada721be7a14))

## [2.0.0-rc.22](https://github.com/middag-io/middag-php-wordpress/compare/v2.0.0-rc.21...v2.0.0-rc.22) (2026-12-29)


### Bug Fixes

* **kernel:** require the framework that explains a service given ready ([31450f6](https://github.com/middag-io/middag-php-wordpress/commit/31450f6d51deb0216aeea4d1827657a7850ed8ae))
* **mail:** close the SMTP connection after a message that failed ([9ccb32c](https://github.com/middag-io/middag-php-wordpress/commit/9ccb32cd78424ddc613a5eca296918fa516f545e))
* **mail:** keep the failure of the message when the connection cannot be closed ([d090f58](https://github.com/middag-io/middag-php-wordpress/commit/d090f58d3fb06e276276893d5698c943d14a6e87))

## [2.0.0-rc.21](https://github.com/middag-io/middag-php-wordpress/compare/v2.0.0-rc.20...v2.0.0-rc.21) (2026-12-29)


### Features

* follow the contracts of the next framework candidate ([8817593](https://github.com/middag-io/middag-php-wordpress/commit/8817593a4342f069425ae343ae828cc33feb19a9))
* **mail:** send no e-mail to a customer out of production ([c510b4d](https://github.com/middag-io/middag-php-wordpress/commit/c510b4d45ed90dd48eed779306b4fc8643d13a9e))


### Bug Fixes

* **bus:** count a lost delivery as an attempt of its type ([61cdd21](https://github.com/middag-io/middag-php-wordpress/commit/61cdd21ad269354fb016cc86a14d74341fa6b98c))
* **bus:** count only a delivery that began as an attempt ([8f63680](https://github.com/middag-io/middag-php-wordpress/commit/8f636809474fd22a9c0598176e39d9fa4935108b))
* **cache:** answer false to a clear with the server off ([9a4956d](https://github.com/middag-io/middag-php-wordpress/commit/9a4956d77f8e4dc1d59936cb805087c6ae927a20))
* **cache:** ask the server once in a request whether it is there ([d8b81dc](https://github.com/middag-io/middag-php-wordpress/commit/d8b81dc2937303bba562584e260889afabaaa0e1))
* **cache:** notice a server that is off, and find what another request stored ([5632b51](https://github.com/middag-io/middag-php-wordpress/commit/5632b51a5cb28ad2788d80b1218f2d5ed35bb368))
* corrections of the 2.0 line over the next framework candidate ([dfb72b5](https://github.com/middag-io/middag-php-wordpress/commit/dfb72b59ec8f6de129606844b29c5b85df380031))
* **database:** leave the table in sight of a drop-in that routes by table ([0dbf443](https://github.com/middag-io/middag-php-wordpress/commit/0dbf443d8e0327eac5f272d880158a0548f1e97c))
* **database:** make each write of the library strict, and keep no value in a failure ([5c73fe6](https://github.com/middag-io/middag-php-wordpress/commit/5c73fe68b1ef84a3ea7e54e1b17a99064bd36e91))
* **database:** save false as 0 in insert() and update() ([8a93608](https://github.com/middag-io/middag-php-wordpress/commit/8a9360819f352ec0fbf521b6391bf370e3412a36))
* **database:** say when another upgrade runs, and give a fixed message to a failure ([0c68b6e](https://github.com/middag-io/middag-php-wordpress/commit/0c68b6e12ec64cfab400ad8f0d29d97298471856))
* **filesystem:** name a changed content, and remove what a dead write left ([6e323ee](https://github.com/middag-io/middag-php-wordpress/commit/6e323ee8cacdabb15c2f1c91530b8c3312d38e83))
* **http:** give every error of the REST API one form ([1989179](https://github.com/middag-io/middag-php-wordpress/commit/1989179339957d8cfb4a60b2678188d39218f25d))
* **http:** give the errors of RestResponse the one form ([6269a70](https://github.com/middag-io/middag-php-wordpress/commit/6269a70d22141ede81c604ec72eb8b2067add8f2))
* **mail:** take a name in the address of the team, and prove who receives ([dd1e193](https://github.com/middag-io/middag-php-wordpress/commit/dd1e19352b9720f0c9cb0710a9a59e3a1f67a577))
* **runtime:** warn of an upgrade once in a minute ([3697574](https://github.com/middag-io/middag-php-wordpress/commit/369757421b1b8feb0ad5ff25e217cf016f4b3b78))


### Documentation

* complete the upgrade guide, the limits and the decisions ([c4dca74](https://github.com/middag-io/middag-php-wordpress/commit/c4dca7426ac90881bfffd5962b141b656e27b8f5))
* say where the number of a repeated key is ([081739c](https://github.com/middag-io/middag-php-wordpress/commit/081739ccc17656c535811fea475648b2e663c2c0))
* upgrade guide, limits and decisions of the next candidate ([dbc3d11](https://github.com/middag-io/middag-php-wordpress/commit/dbc3d1165b7a3e95141a5a3130af14d4e2bb32c7))

## [2.0.0-rc.20](https://github.com/middag-io/middag-php-wordpress/compare/v2.0.0-rc.19...v2.0.0-rc.20) (2026-12-28)


### Features

* **bus:** answer one exit code for each result of the console ([b5f1005](https://github.com/middag-io/middag-php-wordpress/commit/b5f1005951020a4d7f201678c5e320be741eaf7d))
* **bus:** answer who acts in the name of another ([6d5c432](https://github.com/middag-io/middag-php-wordpress/commit/6d5c43278dec29fe6a3a283906b4a6042930698d))
* **bus:** follow the total time and what the application declares ([27f0eda](https://github.com/middag-io/middag-php-wordpress/commit/27f0eda9c0650e0af8d22421d1ec45a05c6ae04b))
* **bus:** give each schedule one run at a time ([3bec0ce](https://github.com/middag-io/middag-php-wordpress/commit/3bec0ceb63324f593ac2f5cc4555508c8b167bc3))
* **bus:** hold a lost delivery when its type asks for it ([162f66e](https://github.com/middag-io/middag-php-wordpress/commit/162f66ef893a85babde1ec9d77824a9c22ae4c86))
* **bus:** let work in the queue ask for more time ([e55fa9b](https://github.com/middag-io/middag-php-wordpress/commit/e55fa9bd485958c139d703bdd02443e26fd6c84d))
* **bus:** run a schedule in the zone of the application, and leave the others alone ([e3a2170](https://github.com/middag-io/middag-php-wordpress/commit/e3a217079378f438a8ac52a4aaef26c61b594afd))
* **bus:** take the longer waits and the UTC hour of the framework ([0643391](https://github.com/middag-io/middag-php-wordpress/commit/064339107bcaad3e9a9a33d9022f5424dc7f6090))
* **config:** a plugin with no settings name of its own is told in the log ([2f5e046](https://github.com/middag-io/middag-php-wordpress/commit/2f5e0468db85de4b383113d51a39c2b8d94b4514))
* **config:** a setting says where its value came from ([72db6ba](https://github.com/middag-io/middag-php-wordpress/commit/72db6ba86872aa27268382794d717cb047c0ed89))
* **config:** say the origin of a setting where a blank is an answer ([5767654](https://github.com/middag-io/middag-php-wordpress/commit/57676544a160f9430ee56e1e3064be3d3a5d6998))
* **database:** name the repeated key and follow the order after a commit ([13ced9c](https://github.com/middag-io/middag-php-wordpress/commit/13ced9cdd17233819acc0747aff5d6541e0c90a0))
* **database:** run work after the outermost commit ([3f6ff5c](https://github.com/middag-io/middag-php-wordpress/commit/3f6ff5c4f4720f05816ddcbc6b9395e29e7ede40))
* **filesystem:** compare a written file with what was given, when the plugin asks ([b7c8723](https://github.com/middag-io/middag-php-wordpress/commit/b7c8723581989b0e9fd299e96de701ce78d57dda))
* **filesystem:** refuse to write over a file unless the call asks to ([a8a8729](https://github.com/middag-io/middag-php-wordpress/commit/a8a8729d7a8a1cb73a29ca3a480be1a61b23c471))
* follow the contracts of the framework ([8815e86](https://github.com/middag-io/middag-php-wordpress/commit/8815e86c9f63ceaf6ba66c78053271cc42b8cf73))
* follow the queue, transaction and access contracts of the framework ([4928f0f](https://github.com/middag-io/middag-php-wordpress/commit/4928f0fc40b121c527f52049d9c9ed33fd7f6969))
* **http:** name the errors as the framework does, with the id of the request ([a35b131](https://github.com/middag-io/middag-php-wordpress/commit/a35b131683424122e4ed68341f12448d179fb527))
* **http:** read a typed date and time in the zone of the site ([1a00ed5](https://github.com/middag-io/middag-php-wordpress/commit/1a00ed559d5609ba5f0249ce7c8b9b29ec480eef))
* **logging:** follow a request by one id in the log, the queue and the calls ([29fce7a](https://github.com/middag-io/middag-php-wordpress/commit/29fce7a27fa3fa4691ea4ffd9e7f18c44a2ff12b))
* **logging:** report an unexpected error of a command and of a recurring tick ([0fed9a2](https://github.com/middag-io/middag-php-wordpress/commit/0fed9a25f8bbec0eb8169f045e279c5c2abfafc0))
* **logging:** turn on the detailed log of one part with a command ([7527ca1](https://github.com/middag-io/middag-php-wordpress/commit/7527ca1273a3d03219faf9d54fe46a3b4d560b95))
* **modules:** say in the log which modules are off, and why ([8090b4b](https://github.com/middag-io/middag-php-wordpress/commit/8090b4bebe9716482eb795ec5708526234d5447f))
* **privacy:** give the places of the modules to the privacy tool of WordPress ([50a425c](https://github.com/middag-io/middag-php-wordpress/commit/50a425c016c324f56d98d649de7e38090d52ce19))
* **runtime:** leave out a module of another plugin that fails ([af86df9](https://github.com/middag-io/middag-php-wordpress/commit/af86df93c3e63a220b887b6078156a643ef8d709))
* **security:** one call ends every login of a person ([7f6b554](https://github.com/middag-io/middag-php-wordpress/commit/7f6b5540b8a3deea2c959a4428c110b3b6c6fdb2))


### Bug Fixes

* **cache:** keep nothing of a transaction that may be undone ([179bee3](https://github.com/middag-io/middag-php-wordpress/commit/179bee372ba06b6d22eaa004d1c8e84a8b38a2b8))
* corrections of the 2.0 line ([6f4347f](https://github.com/middag-io/middag-php-wordpress/commit/6f4347f0203db4a2e784b9aaee0307da162928db))
* **cron:** an interval changed in the code reaches the installed sites ([06ffc62](https://github.com/middag-io/middag-php-wordpress/commit/06ffc626c4e68a820e6c1474fac43817f59dd16b))
* **cron:** the uninstall removes the events of the cron registrar ([e395946](https://github.com/middag-io/middag-php-wordpress/commit/e395946c33ccfa53d8777d80a6b5b517141ae0b8))
* **diagnostics:** answer 2 to a wrong call of the doctor ([833ced2](https://github.com/middag-io/middag-php-wordpress/commit/833ced2ba389e365a4ec67d0ba226f61b8122264))
* **domain:** list of the meta of a user ([843dc2e](https://github.com/middag-io/middag-php-wordpress/commit/843dc2ee8a38cc7458e2127fa135c83fc97ead05))
* **http:** keep the policy of a parent class and of a trait on a route ([0f22d17](https://github.com/middag-io/middag-php-wordpress/commit/0f22d1754858f4ff8a8929040b3503c4f349b28c))
* **http:** method of a REST request ([668a729](https://github.com/middag-io/middag-php-wordpress/commit/668a729ebc1ceb814e97f3d1c75e5989a99e0b2f))
* **http:** say the id of the request in every error, and answer no JSONP ([a80ab14](https://github.com/middag-io/middag-php-wordpress/commit/a80ab146a0831a687f6bf5d666c12f5b93a3e977))
* **http:** the login brings the user back to the page that was asked ([05a0f64](https://github.com/middag-io/middag-php-wordpress/commit/05a0f649645e2ce5b77c58e871192cead3bd9253))
* **logging:** format of a log line ([7575724](https://github.com/middag-io/middag-php-wordpress/commit/7575724e8817a4c8fb31522c84c08380bdfaa0ca))
* **logging:** hide secrets in the lines written before the container ([b6dffec](https://github.com/middag-io/middag-php-wordpress/commit/b6dffecd7a6ee7ac6a23601cb4a089c75e091941))
* **mail:** a mail that fails leaves no address in the log ([544319c](https://github.com/middag-io/middag-php-wordpress/commit/544319ca49a6c7481b79b5458f5abef680aa50c6))
* **privacy:** never let a request look complete when something was left out ([50e2a67](https://github.com/middag-io/middag-php-wordpress/commit/50e2a67d374c97333d2ebc903cfb4446eb62dae8))
* **runtime:** the uninstall of a network goes on after a site that fails ([4a0764f](https://github.com/middag-io/middag-php-wordpress/commit/4a0764f32a71903ac735764823f4c64e7aea4ead))
* **schema:** a failure table that was not created is an error ([3c274ca](https://github.com/middag-io/middag-php-wordpress/commit/3c274caa742e26b9ea39190ae4bb2b282564c5a8))
* **schema:** an upgrade that takes long is not run by a second request ([840a62d](https://github.com/middag-io/middag-php-wordpress/commit/840a62d99ee4e5590481bec7ea7e003aaf1358d9))
* **settings:** password field ([1579237](https://github.com/middag-io/middag-php-wordpress/commit/1579237c9c435a9f7818fddedd80891a2bcedc62))


### Documentation

* **api:** link the promise to its public page ([440b978](https://github.com/middag-io/middag-php-wordpress/commit/440b9789febbfa0b7b52d13b4238873e251417a9)), closes [#217](https://github.com/middag-io/middag-php-wordpress/issues/217)
* **logging:** say that the detailed log needs a factory of the plugin ([f54f9f9](https://github.com/middag-io/middag-php-wordpress/commit/f54f9f912d8d5f56fdb4c937067f22677ce8ab29))
* **runtime:** never keep a hookfile in the uploads folder ([ce60234](https://github.com/middag-io/middag-php-wordpress/commit/ce602343e66589b0b0771f7553ee846c48b3c379))
* say what to do in five entries of the upgrade guide ([9e8d58a](https://github.com/middag-io/middag-php-wordpress/commit/9e8d58a37170732eea2bc0afa0a6fd1d0a56e6a7))
* **upgrading:** say what to do where an entry only said what changed ([149be89](https://github.com/middag-io/middag-php-wordpress/commit/149be89db0a0a405e233ca375b40b1a02745ff1d))

## [2.0.0-rc.19](https://github.com/middag-io/middag-php-wordpress/compare/v2.0.0-rc.18...v2.0.0-rc.19) (2026-12-23)


### Bug Fixes

* **database:** two requests at the same time run the schema upgrade once ([02191b5](https://github.com/middag-io/middag-php-wordpress/commit/02191b515f59aeb88d8b1997362a48c9d334fccf))

## [2.0.0-rc.18](https://github.com/middag-io/middag-php-wordpress/compare/v2.0.0-rc.17...v2.0.0-rc.18) (2026-12-23)


### Bug Fixes

* **bus:** a failed send gives the host a reference to the log ([1fbfbfb](https://github.com/middag-io/middag-php-wordpress/commit/1fbfbfb866c0e9d3c7492595184b76d6c6f76ade))

## [2.0.0-rc.17](https://github.com/middag-io/middag-php-wordpress/compare/v2.0.0-rc.16...v2.0.0-rc.17) (2026-12-23)


### Documentation

* **bus:** send a message with its fact, and state the duties of the failure table ([49e1cdd](https://github.com/middag-io/middag-php-wordpress/commit/49e1cdd777e77bd3f5d592e141e06e8ff97c5af3))
* host wrappers carry the full promise, with one rare exception ([0b754a1](https://github.com/middag-io/middag-php-wordpress/commit/0b754a19d74639b6a574e1fe9b9f8f85d1e71629))

## [2.0.0-rc.16](https://github.com/middag-io/middag-php-wordpress/compare/v2.0.0-rc.15...v2.0.0-rc.16) (2026-12-19)


### Features

* **bus:** accept any durable failure transport for a host transport ([eca7282](https://github.com/middag-io/middag-php-wordpress/commit/eca7282dcf72cb0cadffcd0522ccff19cdf042ac))


### Bug Fixes

* **bus:** count only the failed rows this transport can list ([adb01f3](https://github.com/middag-io/middag-php-wordpress/commit/adb01f337176b4570852551dd63b90e07b599ccf))
* **deps:** require middag-io/framework ^2.0.0-rc.33 ([cc4ab52](https://github.com/middag-io/middag-php-wordpress/commit/cc4ab5235830922795e3d4c890e0df8b819460e9))
* **test:** exempt the refused service loader port from kit coverage ([472b4b5](https://github.com/middag-io/middag-php-wordpress/commit/472b4b573f10ae9ca51737ec72e1c03f1a52942f))

## [2.0.0-rc.15](https://github.com/middag-io/middag-php-wordpress/compare/v2.0.0-rc.14...v2.0.0-rc.15) (2026-12-17)


### Bug Fixes

* **inertia:** write the root class and the scope on the mount element ([fc2cb27](https://github.com/middag-io/middag-php-wordpress/commit/fc2cb274d319ebf11162460683b0cd7d4484b105))
* route env, REST route defaults, the mount root contract, PHPStan level 8 and the coverage gate ([58dd660](https://github.com/middag-io/middag-php-wordpress/commit/58dd66076464c641616174bf4987d5aee0672ed0))
* **routing:** honour route env and carry REST route defaults to the action ([ddc807b](https://github.com/middag-io/middag-php-wordpress/commit/ddc807bdf4b854db8f1a59b64a395739f2efec0c))
* **stan:** make the baseline cover every supported wordpress-stubs series ([e4e146c](https://github.com/middag-io/middag-php-wordpress/commit/e4e146cb9c05be7a95da27df0e0c513597257a6e))
* **types:** resolve the PHPStan level 8 findings of the adapter ([8a98934](https://github.com/middag-io/middag-php-wordpress/commit/8a9893468dc85e8c49ac41b9e1ca10f6f9649d66))


### Documentation

* add the Works like Symfony page of the WordPress adapter ([aca1110](https://github.com/middag-io/middag-php-wordpress/commit/aca1110e67811864e27b8f0ecbc9a1589090692e))
* **api-stability:** say that route defaults reach the action and env is honoured ([4cf98ce](https://github.com/middag-io/middag-php-wordpress/commit/4cf98ce98213b4fe238676be8466d47b103120fe))
* **symfony:** add the Works like Symfony page of the adapter ([4f047fb](https://github.com/middag-io/middag-php-wordpress/commit/4f047fb2ba081fc9078b96c2007467ab10c8cab3))

## [2.0.0-rc.14](https://github.com/middag-io/middag-php-wordpress/compare/v2.0.0-rc.13...v2.0.0-rc.14) (2026-12-15)


### Features

* **http:** read the date input time zone from the WordPress site time zone ([f955fd9](https://github.com/middag-io/middag-php-wordpress/commit/f955fd9e66d94bf9d9e3b9469b5e91034a9440b7))


### Bug Fixes

* **database:** check a table name for a doubled prefix once per site prefix ([deda009](https://github.com/middag-io/middag-php-wordpress/commit/deda009a88a663fd7e88d602b3a03587a176b0e6))
* **database:** check every dbDelta() statement and send no SET DEFAULT for an unchanged default ([46dac31](https://github.com/middag-io/middag-php-wordpress/commit/46dac310a5eaf661aba07e3985326d592ef0ee1a))
* **database:** report a table name that already carries the full prefix ([9be663a](https://github.com/middag-io/middag-php-wordpress/commit/9be663aa1994482b788dc2efbaea0c2fb4169c82))
* **deps:** require middag-io/framework ^2.0.0-rc.25 for the input time zone port ([ebf7139](https://github.com/middag-io/middag-php-wordpress/commit/ebf713936a2fbb7715d9f3a8d34bc212b68984b2))
* **runtime:** claim a site's activation repair with one atomic insert ([63d82be](https://github.com/middag-io/middag-php-wordpress/commit/63d82beaac1780f839d815fb50360af93422e21d))
* **runtime:** repair a site whose activation failed when the network created it ([4301d6d](https://github.com/middag-io/middag-php-wordpress/commit/4301d6dd1d7ddfd237ea6078120a0f498d547795))
* **support:** pass the arguments of a hook to WordPress as positional ones ([1e937d9](https://github.com/middag-io/middag-php-wordpress/commit/1e937d94c8d63586641d936308f85ddc14a6e04d))

## [2.0.0-rc.13](https://github.com/middag-io/middag-php-wordpress/compare/v2.0.0-rc.12...v2.0.0-rc.13) (2026-12-08)


### Features

* **database:** compare defaults by type and let the plugin apply a column change in beforeSchemaUpgrade() ([6370eab](https://github.com/middag-io/middag-php-wordpress/commit/6370eab214c7a4f056edaefe7dff000b70e1bb64))
* **privacy:** key provider factories, fail closed per key and build each at most once ([f992804](https://github.com/middag-io/middag-php-wordpress/commit/f9928046a2e4a5ed23527cc24fcd33701a742c11))
* **privacy:** register a provider factory built only inside the privacy filters ([5bd182d](https://github.com/middag-io/middag-php-wordpress/commit/5bd182d618e68637fc06f868d8329fec2204f5af))


### Bug Fixes

* **database:** always prefix a table name, which is logical only ([86622bb](https://github.com/middag-io/middag-php-wordpress/commit/86622bb68d69c10242d7328ffed9b83a7bf3d5c0))
* **database:** claim UpdateLimit so the query builder limits an update ([fcaef66](https://github.com/middag-io/middag-php-wordpress/commit/fcaef6620fcc9427d09ce59171c1a176e227dd10))
* **database:** fail closed on a changed column even when nothing is added beside it ([7c100cf](https://github.com/middag-io/middag-php-wordpress/commit/7c100cf616460cfcfb97cc30eddc834a5ef8fae5))
* **database:** keep the declared size of text and blob columns and widen old ones on upgrade ([7a8ea56](https://github.com/middag-io/middag-php-wordpress/commit/7a8ea5665e14e5909fa20dadf5f4edc80e63d8a4))
* **database:** run the upgrade step over existing tables on install, guard the lock with a token and tighten default comparison ([c36ec01](https://github.com/middag-io/middag-php-wordpress/commit/c36ec017758dbeeee77f485a3613478c56661af2))
* **runtime:** log a failed activation of a new network site and tell the network admin instead of breaking wp_insert_site() ([bb10a5e](https://github.com/middag-io/middag-php-wordpress/commit/bb10a5e83eae0548d954ac9ae4785adc09f702fa))


### Documentation

* declare the new required logger of the privacy registrar's constructor ([c6bef10](https://github.com/middag-io/middag-php-wordpress/commit/c6bef107a2513139a3c056f10b3a224b245d1bc6))
* say updateOrInsert() now changes one of several matching rows ([db2a10a](https://github.com/middag-io/middag-php-wordpress/commit/db2a10a9c088d66858f4bdd0e9e0ccc992ac94a0))

## [2.0.0-rc.12](https://github.com/middag-io/middag-php-wordpress/compare/v2.0.0-rc.11...v2.0.0-rc.12) (2026-12-08)


### Bug Fixes

* **bus:** name both ways a site gets Action Scheduler when it is missing ([6f8ca70](https://github.com/middag-io/middag-php-wordpress/commit/6f8ca704653f06fd68c39c53c8882b35cbb7047e))
* **deps:** require middag-io/framework ^2.0.0-rc.22 ([92e7790](https://github.com/middag-io/middag-php-wordpress/commit/92e7790db8c97fa3a572753b58c303a455316797))
* **http:** keep the browser's URL as the request URI of a routed request ([5fe94ee](https://github.com/middag-io/middag-php-wordpress/commit/5fe94eefa39807d4fd1bd16af2e6b552cf1f7cea))
* **http:** send a front 401 to the login with the URL the browser requested ([749665b](https://github.com/middag-io/middag-php-wordpress/commit/749665b873b8fa9bc5b793ecf31a6b56c2ba5e43))
* **runtime:** run onActivate() before the activation schedules anything ([ee1dad8](https://github.com/middag-io/middag-php-wordpress/commit/ee1dad88f8ff0fcc5c0179def754ceaead98711c))
* **runtime:** schedule nothing on any site before every site of a network ran its plugin step ([84f5eb2](https://github.com/middag-io/middag-php-wordpress/commit/84f5eb220da4f848ffa3acb7cf9e337475d7b81b))
* **security:** log a warning that names a capability key the map does not hold ([29443eb](https://github.com/middag-io/middag-php-wordpress/commit/29443eb76c35ce9535980ff9d6cad4b6a29a829d))


### Documentation

* state the activation order, the Inertia url, the capability warning and the Action Scheduler message in API-STABILITY ([2051b37](https://github.com/middag-io/middag-php-wordpress/commit/2051b37a0010b5dc8e9852108f62ea8959d9a7e5))

## [2.0.0-rc.11](https://github.com/middag-io/middag-php-wordpress/compare/v2.0.0-rc.10...v2.0.0-rc.11) (2026-12-07)


### Features

* **runtime:** run the plugin lifecycle on every site of a network ([fb74ff4](https://github.com/middag-io/middag-php-wordpress/commit/fb74ff47e2272742bece247e27251f6f34336cc3))


### Bug Fixes

* **bus:** cancel no Action Scheduler action on a site of a network without its tables ([b690b00](https://github.com/middag-io/middag-php-wordpress/commit/b690b00c4bb99f131a1c58856f5e013aaf51bb15))
* **deps:** require middag-io/framework ^2.0.0-rc.21 ([160fcb4](https://github.com/middag-io/middag-php-wordpress/commit/160fcb423346bb10d140bf42f83f7c565fb27640))
* **runtime:** keep a network activation on its own network and bring the failure table back on reinstall ([608050e](https://github.com/middag-io/middag-php-wordpress/commit/608050eceb0acee8d9407cc348315ce04d610abb))
* **runtime:** leave a site that activated the plugin by itself on a network deactivation ([60ad73d](https://github.com/middag-io/middag-php-wordpress/commit/60ad73db443dbc12cbc0c079fbf5ac62273e802b))


### Documentation

* state the network scope and the failure table on reinstall in API-STABILITY ([e837a7c](https://github.com/middag-io/middag-php-wordpress/commit/e837a7c62be92ee4d1fc79f22c9d614ad5559a4a))

## [2.0.0-rc.10](https://github.com/middag-io/middag-php-wordpress/compare/v2.0.0-rc.9...v2.0.0-rc.10) (2026-12-07)


### Features

* **diagnostics:** warn in the boot report and doctor when plain permalinks hide the plugin's front routes ([6d3799e](https://github.com/middag-io/middag-php-wordpress/commit/6d3799e2b1f4a82d093bf501a3e6af65c60a7d3d))
* **domain:** remove UserRepository::currentUserCan(): only the framework gate decides access ([5b6b70b](https://github.com/middag-io/middag-php-wordpress/commit/5b6b70ba609fea00574736b1644e897431ed1c55))
* **http:** bind WpExceptionRenderer, the actor and origin resolvers and the fixed logger chain of WP-009 ([371c77b](https://github.com/middag-io/middag-php-wordpress/commit/371c77bbf8fa73bee7340c2b3cef06e8aea5e6c5))
* **runtime:** one serving plugin handles the main request of a WordPress request ([e78c50b](https://github.com/middag-io/middag-php-wordpress/commit/e78c50b310cedd1ce90dd40e6a7354c457b14d4d))
* **runtime:** register the fatal error guard and the shutdown cleanup once, from the serving plugin's main request ([3cbc408](https://github.com/middag-io/middag-php-wordpress/commit/3cbc408e247a6c2e483ed5339ea58eff297a1a26))
* **runtime:** run the plugin's PluginUninstallInterface entry after the container-free uninstall, logging a failed boot ([a9bcc5e](https://github.com/middag-io/middag-php-wordpress/commit/a9bcc5e7c8bf06dd268918c5b5854cec0cf5e13e))
* **runtime:** set kernel.debug from WpDebug and prove one log line per kernel failure ([4442f44](https://github.com/middag-io/middag-php-wordpress/commit/4442f4404aa8f84008876411679d68d485746b53))
* take the logger by constructor in every adapter class that logs ([6c3f254](https://github.com/middag-io/middag-php-wordpress/commit/6c3f254ff430ea00c2a4b188661df15abe5e6e8d))
* the REST controller base takes the framework's container role, and CapabilityRegistrar::declared() feeds the capability map ([fdfa142](https://github.com/middag-io/middag-php-wordpress/commit/fdfa1420685a95fb11b6cf5173d65bd9f5276753))


### Bug Fixes

* boot on uninstall only for a plugin with an uninstall entry ([1bbe979](https://github.com/middag-io/middag-php-wordpress/commit/1bbe97935beb5ac79cf0f781d324348598a0b905))
* **bus:** resolve no user on WP-CLI and run the framework's user context kit with WP-Cron and WP-CLI ([e6e8cf0](https://github.com/middag-io/middag-php-wordpress/commit/e6e8cf0296e5444904b80e13ca6d11a626b0885e))
* **deps:** require middag-io/framework ^2.0.0-rc.19 ([6a4ded5](https://github.com/middag-io/middag-php-wordpress/commit/6a4ded5868cd4ef176732a6cdb2b4d9193c6f636))
* **deps:** require middag-io/framework ^2.0.0-rc.20 ([5689d92](https://github.com/middag-io/middag-php-wordpress/commit/5689d927d6d200a06f99d02d80977a21c1bce509))
* give the REST base its container when the controller is built, and tighten the port tools ([431e037](https://github.com/middag-io/middag-php-wordpress/commit/431e037142ccfc88433d5563c0f46cbceaff74a9))
* **http:** answer the renderer's envelope for a REST failure outside the kernel and keep an empty JSON object ([51d8118](https://github.com/middag-io/middag-php-wordpress/commit/51d8118552db81684fc48905911cb4e94b65fd7d))
* **http:** keep a sub-request response that used the session or embeds a nonce private ([951233c](https://github.com/middag-io/middag-php-wordpress/commit/951233ceb3cdf663c6dfacdd37b65d04d24a174b))
* **http:** take as outermost only the dispatch of the route and method WordPress serves ([22185d2](https://github.com/middag-io/middag-php-wordpress/commit/22185d2cee1b2003022616da6590f95bd6160d31))
* keep the REST base's setContainer() free of a service-contracts attribute ([75df8bb](https://github.com/middag-io/middag-php-wordpress/commit/75df8bb8470795f069855560627ff8709671ca8c))
* **runtime:** log the first line of a fatal message, without PHP's stack trace ([6c106f2](https://github.com/middag-io/middag-php-wordpress/commit/6c106f2dc446a67a56af58162763d192959b94f2))
* **runtime:** repeat the container-free uninstall cleanup after the boot of the uninstall entry ([ca11865](https://github.com/middag-io/middag-php-wordpress/commit/ca118651e189d11245c4c92f55a6cd23ca0ff291))
* **runtime:** show debug detail in a response only with the display of errors on, and redact the remaining WordPress secrets ([e576452](https://github.com/middag-io/middag-php-wordpress/commit/e576452771abd62675e91c016c26c1e48b92ff06))


### Refactoring

* **http:** promote the renderer's WpDebug as $debug, apart from the parent's private switch ([48407b2](https://github.com/middag-io/middag-php-wordpress/commit/48407b2c49399a883f6bde84e4dd997cbb15fff2))


### Documentation

* name the kernel before its container as the one logger builder in WP-009 and list the constructor changes ([096eab6](https://github.com/middag-io/middag-php-wordpress/commit/096eab636e897dccee918764499be1db7171666a))
* record the serving plugin in WP-011, WP-007 and API-STABILITY ([fe5b6a6](https://github.com/middag-io/middag-php-wordpress/commit/fe5b6a6bc855d127b66c9e7f86b60b28bf8d49e2))

## [2.0.0-rc.9](https://github.com/middag-io/middag-php-wordpress/compare/v2.0.0-rc.8...v2.0.0-rc.9) (2026-12-07)


### Features

* check the failure table in the boot report and doctor of every plugin that has one, with no check to declare ([d616a1f](https://github.com/middag-io/middag-php-wordpress/commit/d616a1ffb8d77c33e5d1b599f6dc0be4012d90f1))
* **http:** InertiaAdapter::isInertiaRequest() reads the request the entry built ([5cbd674](https://github.com/middag-io/middag-php-wordpress/commit/5cbd6749ae4f958233604f87ff8e732026f78771))
* **http:** WpResponseEmitter replaces the own response emitter contract ([963da92](https://github.com/middag-io/middag-php-wordpress/commit/963da92eece8428b1152844eff94f23d80ae21a1))
* keep failed messages in the plugin's table, claimed by one runner ([1b93d6d](https://github.com/middag-io/middag-php-wordpress/commit/1b93d6d515737454bd9e3e0f7bc14780c9f5ac03))
* project recurring commands to Action Scheduler and WP-Cron and refuse what neither can run ([2c47d9e](https://github.com/middag-io/middag-php-wordpress/commit/2c47d9ebcc7661f708d5be6c92dc95310ee7e8a2))
* run Symfony's failed-message commands over the failure table from WP-CLI or an admin page ([78017b1](https://github.com/middag-io/middag-php-wordpress/commit/78017b14a2fd4d368b91fe5b212ba55297255949))
* run the framework's failed-message commands and middag:recurring:run from one console, passing the options WP-CLI parsed ([a003ac0](https://github.com/middag-io/middag-php-wordpress/commit/a003ac0ba783e63d88f46fc8e161e8988db5815d))
* send queued messages through Action Scheduler or a leased WP-Cron fallback and run each as its user ([4f50c72](https://github.com/middag-io/middag-php-wordpress/commit/4f50c72594bf1129ce24c9cbaf451de84b6b0a51))
* wire the messenger into the bootstrap, the boot and the lifecycle of the plugin kernel ([a150387](https://github.com/middag-io/middag-php-wordpress/commit/a150387a5547f0bf4fe93221f64acd10260c3ff8))


### Bug Fixes

* **bus:** never copy or fail a redelivered Action Scheduler action twice ([ec9a7fb](https://github.com/middag-io/middag-php-wordpress/commit/ec9a7fb0c19887971d28110556c946f570af19c0))
* **bus:** resolve no user in the whole loopback request of the Action Scheduler async runner ([f626b99](https://github.com/middag-io/middag-php-wordpress/commit/f626b993ba4bfbc5576ea16d9a69d625aebfc4fb))
* **bus:** resolve no user in WP-Cron and the Action Scheduler runner ([e1edc9f](https://github.com/middag-io/middag-php-wordpress/commit/e1edc9fc960e60ab394c1631888182ae10c5d2dd))
* check the dumped parameters after the framework drops the transport topology ([87e09e5](https://github.com/middag-io/middag-php-wordpress/commit/87e09e5c3c2c5f666edb1cdf93615b9ed8906de7))
* claim a failed action before its redelivery so two runners make one copy ([811e083](https://github.com/middag-io/middag-php-wordpress/commit/811e0830a1806457ff818467a41bdaf55d4c180f))
* claim every failed message the commands read and keep the delay of a retry that failed again ([0c69488](https://github.com/middag-io/middag-php-wordpress/commit/0c694884926fc14db02efd5a31ee054cccb787f5))
* **deps:** require middag-io/framework ^2.0.0-rc.16 ([75ba42e](https://github.com/middag-io/middag-php-wordpress/commit/75ba42e98a31297e1a234771468ab725e0e236c9))
* **deps:** require middag-io/framework ^2.0.0-rc.18 ([6a3ff45](https://github.com/middag-io/middag-php-wordpress/commit/6a3ff45cb2b51e0870c3d2ced74fd60997ff8561))
* derive the failure table from the table prefix so no name reaches a WordPress table ([c356340](https://github.com/middag-io/middag-php-wordpress/commit/c356340f1395171435219a4d01e039d51cc6726c))
* dispatch a recurring command with no current user, whoever loaded the runner request ([a58f931](https://github.com/middag-io/middag-php-wordpress/commit/a58f93133d3812e10b0c7084b7c371227575ee64))
* fail the messenger compile closed and keep every delivery the task cannot run in the failure table ([38ff45c](https://github.com/middag-io/middag-php-wordpress/commit/38ff45c02d41a4bff4d65fbdf6657b4be0649b80))
* fingerprint the rewrite rules and the session record without serialize() ([ee952d4](https://github.com/middag-io/middag-php-wordpress/commit/ee952d46d3f977873638373cb9de8c1bc171fb68))
* **http:** keep the response status under status-hint headers and emit the admin shell through its own emitter ([f2b689b](https://github.com/middag-io/middag-php-wordpress/commit/f2b689b256ab2b12490ccb4cac5a03ade6a3865f))
* name the redelivery claim status with the neutral marker and prove it fits the column ([182acb0](https://github.com/middag-io/middag-php-wordpress/commit/182acb0df784ed334eafd1a0918bc7b821c0647b))
* refuse a failure table without the connection that creates it ([bfd6f76](https://github.com/middag-io/middag-php-wordpress/commit/bfd6f767ea4a22740bdb1305408de6be136af71f))
* require a literal DSN scheme and allow placeholders after it, so a transport credential stays out of the dumped container ([1e662a2](https://github.com/middag-io/middag-php-wordpress/commit/1e662a2c698cb18e2391097128559745e682a7a6))
* retire a redelivered action with its logs, skip the copy of a timed-out run that completed, and send a copy that no longer fits to the failure table ([6c79353](https://github.com/middag-io/middag-php-wordpress/commit/6c7935322dcf92bcf9a31e07ae601befd42f65c3))
* send a delivery past the redelivery cap to the failure table and keep a throwing task inside the WP-Cron callback ([5b224f9](https://github.com/middag-io/middag-php-wordpress/commit/5b224f9c902dc8becb77199c8071f3d536b2326b))
* send a given-up message with the failure stamps and count redeliveries alike on both hosts ([7da4247](https://github.com/middag-io/middag-php-wordpress/commit/7da4247b58324c42ad808b33a5ae633a1d46239f))


### Refactoring

* give every access requirement the component's token id ([906db1a](https://github.com/middag-io/middag-php-wordpress/commit/906db1a268b45c5eded7ced3f78e92522d863220))
* name the consumer a plugin across the messenger, as the rename on main does ([b5c9d99](https://github.com/middag-io/middag-php-wordpress/commit/b5c9d99fd3cf5117c60f5ad232d2428aeb42b48e))
* name the consumer a plugin in the failed-message commands and the cron fixture, as the rename on main does ([932024d](https://github.com/middag-io/middag-php-wordpress/commit/932024d23f04763a14d01d851a0cb12f2c7ac6ec))
* read the messenger topology and the recurring commands through the framework's compile-time readers ([ff59cb5](https://github.com/middag-io/middag-php-wordpress/commit/ff59cb53b61b1462563daa9ebe8b85146a23a910))
* remove the jobs API beside the bus and guard every cron registrar callback ([a3bb6ff](https://github.com/middag-io/middag-php-wordpress/commit/a3bb6ff929b949e70128dac0a892c8b6883b4ace))


### Documentation

* close the WP-007 rows, the Inertia consumer impact and the redelivery limits of WP-010 ([5bcf2b9](https://github.com/middag-io/middag-php-wordpress/commit/5bcf2b9b51ea550b0a2df55cd9e4a010cc697413))
* name the consumer a plugin in the integration setup comments ([cdcb5e9](https://github.com/middag-io/middag-php-wordpress/commit/cdcb5e966660500f40cffe27f134477fb4dbc66a))
* record the fail-closed compile, the claiming failure transport, the redelivery cap and the WP-Cron limits in WP-010 and API-STABILITY ([ab4b50f](https://github.com/middag-io/middag-php-wordpress/commit/ab4b50f17d56a5b5d471e80573af21263a25fd6f))
* record the failed-message commands, the recurring commands and the jobs API removal in WP-010, WP-011, WP-009 and API-STABILITY ([1e26c0f](https://github.com/middag-io/middag-php-wordpress/commit/1e26c0f289010a130dd6c1e0bab6f345c0b82961))
* record the messenger console, the recurring run command and the WP-CLI options in WP-010, WP-006, WP-011, README and API-STABILITY ([8367d29](https://github.com/middag-io/middag-php-wordpress/commit/8367d299901b3fb72956eeb5f09df5ee6d85f6ab))
* record the messenger of WordPress in WP-010, WP-011 and API-STABILITY with its guarantees and consumer impact ([165bb06](https://github.com/middag-io/middag-php-wordpress/commit/165bb06665aec155cfe62a274498523a68d1c00b))
* record the retired original, the superseded copy and the 7936-character limit in WP-010, README and API-STABILITY ([4dddbc4](https://github.com/middag-io/middag-php-wordpress/commit/4dddbc46e9a19686cd194aff8c6d64077e48bbaa))
* record the status hints, the shell emitter and the private emitter alias in WP-007, and fix the rule 8 row of WP-010 ([91f7452](https://github.com/middag-io/middag-php-wordpress/commit/91f74523093d869e93fe2b3b67acad195021bc5d))
* state the claim bound of the failure table and the prefix rule of its name ([fc955db](https://github.com/middag-io/middag-php-wordpress/commit/fc955db59a9abd32c5e597f76442a2ecea2f9d52))
* state the derived failure table name and that no WordPress table is created or dropped ([3c71e97](https://github.com/middag-io/middag-php-wordpress/commit/3c71e97161b1d6a69894ea36db3247f527fea9f7))
* state the literal DSN, the aligned redelivery count and the failure stamps in the consumer impact ([54de731](https://github.com/middag-io/middag-php-wordpress/commit/54de7314e4b917dea7d983b4f53e7e945cf2c3c3))
* state the literal scheme rule and drop the stale reading of the transports parameter from WP-010 ([968cefd](https://github.com/middag-io/middag-php-wordpress/commit/968cefd95343bb217207a44be9f3f8510fb360be))
* WP-007 emission rules, WP-006 rule 9 and the emitter consumer impact in API-STABILITY ([159f01e](https://github.com/middag-io/middag-php-wordpress/commit/159f01e4fc6884064535f0c5c961b555af1359de))

## [2.0.0-rc.8](https://github.com/middag-io/middag-php-wordpress/compare/v2.0.0-rc.7...v2.0.0-rc.8) (2026-12-07)


### Features

* bind the filesystem port to a protected store with the controls of the container dump ([c5eb4c1](https://github.com/middag-io/middag-php-wordpress/commit/c5eb4c1a99d139ff9c8e328c3b9e206db223b85f))
* bind the transaction manager over the wpdb adapter and run the version tracker kit ([6979411](https://github.com/middag-io/middag-php-wordpress/commit/6979411290531ed81b2d9f1d31eabb7128d67f23))
* guard every outgoing request with the WordPress destination guard over the framework's guarded client ([1fcf8b0](https://github.com/middag-io/middag-php-wordpress/commit/1fcf8b0f6a2a61a8aa8759f8912b122c1e38dc32))
* mark the transaction manager, component name resolver, facade loader and kernel `[@api](https://github.com/api)` ([567daf2](https://github.com/middag-io/middag-php-wordpress/commit/567daf2f37a616724925ce7688b83296975c8bf3))
* name the consumer a plugin, not a product, in the public names ([3e2a95e](https://github.com/middag-io/middag-php-wordpress/commit/3e2a95e57354e00bf5459d9ba094066937afefa6))
* remove CacheSupportPsr16 and run the cache kit on both backends ([603e1aa](https://github.com/middag-io/middag-php-wordpress/commit/603e1aaa1c31fd5b291f4646e925437d07795a42))
* report the transaction depth of the wpdb connection adapter ([e029259](https://github.com/middag-io/middag-php-wordpress/commit/e0292599f15cece67785e4ca395faf6bbd7a5640))
* resolve the native component of a WordPress plugin as its slug ([053db63](https://github.com/middag-io/middag-php-wordpress/commit/053db63a3886e3b2301dc9130f17ba3dcbd2c5a1))
* ship the plugin schema test case and run it on a fixture domain ([a3ea700](https://github.com/middag-io/middag-php-wordpress/commit/a3ea700be58204f1e649ff8c8ec7b737adca5149))


### Bug Fixes

* check the default token id on an admin request that matches no route ([f36867c](https://github.com/middag-io/middag-php-wordpress/commit/f36867cd9fee19f389aaf2cfe0a1c467823a80a2))
* compare the object cache answer with true so a null answer selects the transient backend ([51b7831](https://github.com/middag-io/middag-php-wordpress/commit/51b7831207f350c08cb8abecf9009a7c888a84e6))
* confirm a bearer token only when it set the current user ([d53fb06](https://github.com/middag-io/middag-php-wordpress/commit/d53fb0616b7a4e819d2dac44ddeac92e35d4f4b5))
* **deps:** require middag-io/framework ^2.0.0-rc.14 ([843e1bd](https://github.com/middag-io/middag-php-wordpress/commit/843e1bd012cbd950807fb2d2373cec2c781b8d32))
* **deps:** require middag-io/framework ^2.0.0-rc.15 ([e353ba9](https://github.com/middag-io/middag-php-wordpress/commit/e353ba9b40816f00cb212f110705b60d9ec7e25f))
* end a transaction on a deadlock the work caught ([8e1ec35](https://github.com/middag-io/middag-php-wordpress/commit/8e1ec3510fb61e8fd81b65afac22fd02f3d45db6))
* end a transaction whose database session wpdb replaced ([3645261](https://github.com/middag-io/middag-php-wordpress/commit/36452614cd0ff29dd07cca97c5e70af991004436))
* end the transaction on a full lock table, which InnoDB rolls back whole ([523583e](https://github.com/middag-io/middag-php-wordpress/commit/523583e308b1bfc2d73047cf1a83c977de4369be))
* end the transaction on MariaDB's record changed since last read (1020) ([273d98a](https://github.com/middag-io/middag-php-wordpress/commit/273d98a73103c0076ff67b0b35d4a4b1fa35d62c))
* give the destination guard the site proxy from the client options ([8f1bb16](https://github.com/middag-io/middag-php-wordpress/commit/8f1bb16ce74861b7bb2f49dbf332f5eb53586325))
* give the temporary file of a protected store write an inert extension ([1b1ff27](https://github.com/middag-io/middag-php-wordpress/commit/1b1ff275e126d2f216bf5da0086f360f95fc982e))
* keep refusing link-local and metadata addresses for a host the site allows ([b9b0a24](https://github.com/middag-io/middag-php-wordpress/commit/b9b0a242b08b0e55957eced78515027b06d157de))
* keep the namespace version and the options cache when the transient cache clears ([408b522](https://github.com/middag-io/middag-php-wordpress/commit/408b5223f0a38b7697084a11b4269d8f6639c736))
* leave room for the group and the drop-in prefix in object cache ids ([616fd9b](https://github.com/middag-io/middag-php-wordpress/commit/616fd9ba37331b7a2362af14761ef95cfbad16bb))
* name the default protected store with a random segment and refuse page extensions ([43846d1](https://github.com/middag-io/middag-php-wordpress/commit/43846d13facba42a4c1c9f17cdd99d6e3357c2cd))
* never collect the transients of a neighbour cache group on clear ([53094cb](https://github.com/middag-io/middag-php-wordpress/commit/53094cbe122fc6cbe8e6e481082c41c098559ab5))
* never report a commit of a transaction the server ended ([ecfa87b](https://github.com/middag-io/middag-php-wordpress/commit/ecfa87bd787d638b7f4bf9d3f02cfbb799918db7))
* never report a commit when a statement sent past the adapter ended the transaction ([440fb08](https://github.com/middag-io/middag-php-wordpress/commit/440fb087cd14d76e2c3c86bf40142afa461a6108))
* quote every name of the plugin schema and write the integer display width MariaDB reports ([3da3f51](https://github.com/middag-io/middag-php-wordpress/commit/3da3f5105726333f74e49495359e065d961734f2))
* read a missing object cache as the transient backend and keep transient values binary-safe ([fb1c40b](https://github.com/middag-io/middag-php-wordpress/commit/fb1c40bc4c13c4b3fc1b4406c175f552560132f1))
* read facade class and short names through reflection so one class spelled two ways is no collision ([b91653c](https://github.com/middag-io/middag-php-wordpress/commit/b91653c4a5382187416a2bd525c799640074c195))
* read the component of a library version mismatch ([14bd3fa](https://github.com/middag-io/middag-php-wordpress/commit/14bd3fa65ca6862fedeea18ad46f73a095fa2cb4))
* read the guarded statement without its version-gated comments too, and refuse the Oracle-mode blocks of MariaDB ([fd1c50c](https://github.com/middag-io/middag-php-wordpress/commit/fd1c50c20f754628cf336715391a1bc6cffe28b0))
* refuse a bindto option of the caller on the WordPress HTTP client ([a683b24](https://github.com/middag-io/middag-php-wordpress/commit/a683b24c1bc420fdef88bcf10559411a99b200ac))
* refuse a cache group over 40 characters when the product options are built ([c23580d](https://github.com/middag-io/middag-php-wordpress/commit/c23580d8b783884e57bec02f930b548994d67925))
* refuse a graceful operation that returns a Throwable ([c337ecc](https://github.com/middag-io/middag-php-wordpress/commit/c337ecce634cca3baf19fce0ea91b3d4c29c880a))
* refuse a proxy or no_proxy of the caller so the HTTP client only ever uses the site proxy ([c00a05d](https://github.com/middag-io/middag-php-wordpress/commit/c00a05d5ed7f894fcbd888dd1bff4f5fe34e3d82))
* refuse a quoted adapter savepoint name, a non-ASCII label and a quoted autocommit with no space ([e59b54d](https://github.com/middag-io/middag-php-wordpress/commit/e59b54d2c609d5cc4a99475368f6ae0c351f1afe))
* refuse a request target in the curl options of a WordPress request ([947a85e](https://github.com/middag-io/middag-php-wordpress/commit/947a85e377567b7af8323c673182cfbc7678017e))
* refuse a SAVEPOINT that reuses an adapter savepoint name inside a boundary ([31a83c4](https://github.com/middag-io/middag-php-wordpress/commit/31a83c4d5d972c7de5b2f981321d336c0128b3b9))
* refuse a script extension in a name of the protected store ([f4f5efb](https://github.com/middag-io/middag-php-wordpress/commit/f4f5efbc46d102f5ecf4e0bd3fc4f28ee81ab4b5))
* refuse a site proxy at a cloud metadata or host-agent address ([3260614](https://github.com/middag-io/middag-php-wordpress/commit/32606141a86561e6f9580ece98796cebe2dbb5b0))
* refuse DDL and writes that would commit outside a transaction boundary ([7d1419f](https://github.com/middag-io/middag-php-wordpress/commit/7d1419fc9a9f1533d310b6ca84f81676e6caabb6))
* refuse quoted autocommit, compound statements, CALL, EXECUTE and the missing implicit commits inside a boundary ([c8d83c9](https://github.com/middag-io/middag-php-wordpress/commit/c8d83c9995fb1cae27a7894d0f3e047f55dd196e))
* refuse statements that end the open transaction inside a boundary ([b443c3f](https://github.com/middag-io/middag-php-wordpress/commit/b443c3f4c4d81cacbb4d344cdfcf4628dab57690))
* refuse store names Windows would trim into another extension ([12aef5a](https://github.com/middag-io/middag-php-wordpress/commit/12aef5a9ceb701ddc4239cae30d2556bc54ee226))
* refuse the Alt-Svc, HSTS and resolver address curl options by number ([9d58e18](https://github.com/middag-io/middag-php-wordpress/commit/9d58e18b5ed5b9dd10a058735d3e9a5887c68ce3))
* refuse the cloud metadata addresses outside 169.254/16 for every host, and judge a scoped address without its zone id ([4a723d3](https://github.com/middag-io/middag-php-wordpress/commit/4a723d350eb77c8d14769b5596cd4f1ffe5b1a18))
* refuse the curl options that send a WordPress request elsewhere ([645edd0](https://github.com/middag-io/middag-php-wordpress/commit/645edd09a87b96a48a56dd22af87f96fd3b6f239))
* refuse the IPv6 metadata addresses of GCP and Scaleway for every host ([e38f00b](https://github.com/middag-io/middag-php-wordpress/commit/e38f00b3357791a81659255d925b9f34d4135e99))
* resolve only the site proxy in the WordPress destination guard ([b302444](https://github.com/middag-io/middag-php-wordpress/commit/b3024444e46e1450d4acb6994a0c73874fe6ecda))
* roll back a failed boundary on the primary when its session check fails ([b4ac656](https://github.com/middag-io/middag-php-wordpress/commit/b4ac6566e881956f7f9a0c8f00e6a127e7079a6d))
* roll back a new transaction whose session id cannot be read ([d205fd8](https://github.com/middag-io/middag-php-wordpress/commit/d205fd8d9c3bb4dedfe0d6ecdeab404626ec16a5))
* roll back the transaction when a control statement throws instead of failing ([0e1e430](https://github.com/middag-io/middag-php-wordpress/commit/0e1e4302c5ade7687bd72efc652f4a4a6779aade))
* share the transaction state of a connection between the adapters over it ([b244c8b](https://github.com/middag-io/middag-php-wordpress/commit/b244c8b9999246c22cc7075fc7e1a47459c26ab5))
* store only names whose every extension is on an inert list, and send nosniff and attachment from the deny files ([b2ab937](https://github.com/middag-io/middag-php-wordpress/commit/b2ab937372b2d68376e1b63b67d3506954b9657d))
* take log off the inert list of the protected store, since Debian and Ubuntu Apache send it with no Content-Type ([4694a62](https://github.com/middag-io/middag-php-wordpress/commit/4694a62fd66d78de461b486bb8e0a721126d21b8))
* version the shared transaction state and fail closed on an unknown one ([bc875c2](https://github.com/middag-io/middag-php-wordpress/commit/bc875c24bae77e7bb71030f5357e7e15ce832ef3))


### Refactoring

* move the private directory controls of the container dump into one class ([8d2b6ee](https://github.com/middag-io/middag-php-wordpress/commit/8d2b6eea11a3eadc91d0247b5c3da8b1b4f8262c))
* set the protected store's state through one initializer without readonly properties ([6f6190d](https://github.com/middag-io/middag-php-wordpress/commit/6f6190dff8adc8692b94264bedd53ad54aaa8add))


### Documentation

* a bearer token check names the user its token set, the only cross-origin guard of a bearer write ([75565d3](https://github.com/middag-io/middag-php-wordpress/commit/75565d3b18f2ba68658520343e2653b860800b9d))
* describe the shared transaction, its ended cases and the nested failure wrapper ([c970def](https://github.com/middag-io/middag-php-wordpress/commit/c970deff70d5757adb834a1653d1c11763e19ce1))
* drop log from the inert list of the protected store and name the Debian types ([454b583](https://github.com/middag-io/middag-php-wordpress/commit/454b5837e48fd0171a9bba389f0337a6bfdc9810))
* list bindto among the refused options of the WordPress HTTP client ([c000c51](https://github.com/middag-io/middag-php-wordpress/commit/c000c5182bfbecafc1dd2a3af84a6262d62c89ff))
* list every refused connection option and the transaction limits in the consumer impact ([4ce5e63](https://github.com/middag-io/middag-php-wordpress/commit/4ce5e63f224fb32f63fad1cde634fed133d449ad))
* list the ambient credentials of framework rc.15 as released ([5c60488](https://github.com/middag-io/middag-php-wordpress/commit/5c60488a1c181255586dcf0f4a2ec3cf0a77d73c))
* list the inert extensions of the protected store and the headers of its deny files ([a0b7259](https://github.com/middag-io/middag-php-wordpress/commit/a0b7259843c2ce93021429b0d5ef680aa4e2a4de))
* list the table names constructor argument among the plugin renames ([6881cd6](https://github.com/middag-io/middag-php-wordpress/commit/6881cd6b03dcff3f1c76478a8dc3b4275f81cead))
* name every address the HTTP guard refuses for any host ([d5e7c75](https://github.com/middag-io/middag-php-wordpress/commit/d5e7c753ce390c4f3227f3b4863f103ce76678aa))
* name the IPv6 metadata addresses of GCP and Scaleway the HTTP guard refuses ([d296523](https://github.com/middag-io/middag-php-wordpress/commit/d29652394fb9bbeb6119a6a7ed2e2d7f275c1e97))
* note the script extensions the protected store refuses and the AllowOverride its .htaccess needs ([9d5c3db](https://github.com/middag-io/middag-php-wordpress/commit/9d5c3db58353788251fb550b2a2a524848871bac))
* record that the HTTP client refuses a proxy of the caller ([9c56ac6](https://github.com/middag-io/middag-php-wordpress/commit/9c56ac6e2fa2cc24909831e07abad0e0cdc7a5c4))
* record the component name resolver as coded and bound ([33ec489](https://github.com/middag-io/middag-php-wordpress/commit/33ec4895cbcb53886464f8c3235b8b1671735760))
* record the guarded HTTP client, the cache kit, the protected store and the data kits in the ADRs, API-STABILITY and the README ([ac0ea91](https://github.com/middag-io/middag-php-wordpress/commit/ac0ea9126ea8201bde6d69bfdd62ceb9a1b2a741))
* record the plugin's default token id, the stateless order and the proxy refusals of framework rc.15 ([463ba20](https://github.com/middag-io/middag-php-wordpress/commit/463ba20436b6fa557610bb033b618984b3a80241))
* say that a redirect to a non-http scheme is returned unfollowed, not refused ([d4e6e68](https://github.com/middag-io/middag-php-wordpress/commit/d4e6e686ec191dc6ecfc161bd25c098e0986449d))
* state how the outermost savepoint and the refused statements keep a boundary from reporting a commit ([3f6920f](https://github.com/middag-io/middag-php-wordpress/commit/3f6920fda6c8849a37e2184af799f23251dd4597))
* state that a rollback does not undo a write to a table without transactions ([3434178](https://github.com/middag-io/middag-php-wordpress/commit/34341782601801117d25955234f8661c8440e253))
* state that execute() refuses a SAVEPOINT with an adapter savepoint name ([ce95d67](https://github.com/middag-io/middag-php-wordpress/commit/ce95d67e4796ac56f2160521a002caede0551a13))
* state that the protected store adds no encryption or MAC and name its random segment ([df1fce2](https://github.com/middag-io/middag-php-wordpress/commit/df1fce2680756300971938eeb691648a264ebe1e))
* state that the statement guard also reads past version-gated comments and refuses the Oracle-mode blocks ([0580179](https://github.com/middag-io/middag-php-wordpress/commit/0580179982c5832bedea1a3ef2ba8733224bb357))
* state that uninstall keeps the protected store and how a product deletes it ([10f11de](https://github.com/middag-io/middag-php-wordpress/commit/10f11de593ca1e125d4481337591f49cff4e48ef))
* state the over-refusal of temporary tables and what the statement guard does not read ([2cea5a8](https://github.com/middag-io/middag-php-wordpress/commit/2cea5a8bca6aef9c5ab6ae0a7f7db1749776caa6))

## [2.0.0-rc.7](https://github.com/middag-io/middag-php-wordpress/compare/v2.0.0-rc.6...v2.0.0-rc.7) (2026-12-06)


### Features

* gate privacy exporters and erasers through the callback gate ([16db685](https://github.com/middag-io/middag-php-wordpress/commit/16db685e83843bbf634933b32fc34e9a509586fa))
* settings pages take a mapped capability key and gate their page callback ([7933967](https://github.com/middag-io/middag-php-wordpress/commit/7933967f68bce0b5c0a685a1bab455b8d249b5ba))


### Bug Fixes

* answer 500 for an unlisted host error code on an admin or a front request ([4d7532c](https://github.com/middag-io/middag-php-wordpress/commit/4d7532c6adcef7750dd286b07204ca5d9d62a2f4))
* bind the session in the product kernel and give the CSRF verifier the host session ([fb2acd6](https://github.com/middag-io/middag-php-wordpress/commit/fb2acd6bd45e3cebf4c8a816673d3258ac5c34c7))
* decide the CORS headers of a REST route of the kernel on the dispatched response, so ?_envelope cannot bring back WordPress's ([efc1be4](https://github.com/middag-io/middag-php-wordpress/commit/efc1be4c6ddf69febebb24b2ed79165fe713d99f))
* end a refused callback even when the wp_die() handler returns ([c189def](https://github.com/middag-io/middag-php-wordpress/commit/c189defc940544d2bd080ff13b104a385b0840b0))
* fail a refused privacy export with a WP_Error instead of an empty page ([e54cc1a](https://github.com/middag-io/middag-php-wordpress/commit/e54cc1aa2c9325fa9855dba81a33d557b2169b82))
* fail the compile for a login-only callback action of a class read by id ([ffee2bb](https://github.com/middag-io/middag-php-wordpress/commit/ffee2bb00549d73e04235c9ada0ea85dd373137a))
* fail the compile for a REST route that requires login and declares no capability ([f2a7bc6](https://github.com/middag-io/middag-php-wordpress/commit/f2a7bc602372b1a215441342a35aed912c68084a))
* gate WordPress callbacks outside the kernel through WpCallbackGate ([eeac4e0](https://github.com/middag-io/middag-php-wordpress/commit/eeac4e00811dea717cfc1044124cb35b9b4cbb59))
* give each product a session over user meta and transients, with no PHP session ([1538f36](https://github.com/middag-io/middag-php-wordpress/commit/1538f36821c55a7283238c951dc2bc751d0ddc7e))
* give REST one authorization model through the framework gate ([991f822](https://github.com/middag-io/middag-php-wordpress/commit/991f82207f1c67963fa24d93f1333587a2c2fca5))
* keep a response that carries a fresh session cookie private under the cache-control opt-out ([87aba0e](https://github.com/middag-io/middag-php-wordpress/commit/87aba0ea690c9e2c5567418f7083ab663a875a8e))
* list REST routes registered directly through WpRestKernel in the route access report ([dab6d7b](https://github.com/middag-io/middag-php-wordpress/commit/dab6d7b930f29087a5e129efa28d0b121d9c0426))
* mark the endpoints of a REST kernel with an object token instead of spl_object_hash() ([2c6dc86](https://github.com/middag-io/middag-php-wordpress/commit/2c6dc869dc96b9598ac368fcdebdd8e41798f5de))
* never treat a safe method WordPress overrides into a write as stateless, and key the logged-in session by site ([034554b](https://github.com/middag-io/middag-php-wordpress/commit/034554ba1c8ead9f8a1689083be1ef97e8d0b583))
* pin the reader, the request factory and the authenticator of the REST entry after the compile ([4a696c7](https://github.com/middag-io/middag-php-wordpress/commit/4a696c7d3c56a2e3bb1847d227b6e37ecf9b0afd))
* push each staged setting to register_setting() once ([dcbfc2b](https://github.com/middag-io/middag-php-wordpress/commit/dcbfc2b51ce82f587b89ea06c948edb5d810d629))
* read static actions and a routed routes() method in the REST access compile check ([e5d3d1f](https://github.com/middag-io/middag-php-wordpress/commit/e5d3d1f1d0f96743ea96f5c72f2ee880b59456da))
* refuse a front route whose rewrite rule another front route holds ([18adf9c](https://github.com/middag-io/middag-php-wordpress/commit/18adf9c22c00b3ef87c0608a063d0901c32378a0))
* refuse a Settings field named after an option of WordPress or of another group ([9ccc740](https://github.com/middag-io/middag-php-wordpress/commit/9ccc7407e3ff656f27a4ffcf94cc415d91b91ffe))
* refuse at registration a REST action that is not a public instance method or requires login with no capability ([58ebf86](https://github.com/middag-io/middag-php-wordpress/commit/58ebf86279258e81dbda00f40d70edb925817749))
* refuse unknown host authentication errors and adopt every request the factory builds ([ac987a6](https://github.com/middag-io/middag-php-wordpress/commit/ac987a639c54dfd9ac2de04b4745396dbc2f35f6))
* refuse WordPress's own option groups in a Settings page registration ([14d5192](https://github.com/middag-io/middag-php-wordpress/commit/14d5192a6c6dad76dcace6eed5dd778991d08da6))
* remove the XSRF-TOKEN cookie from every response ([f69a16d](https://github.com/middag-io/middag-php-wordpress/commit/f69a16dd0a6af98ebe67269df9f2b68327d4ecbd))
* remove WordPress's CORS headers from a response no endpoint answered on a REST path of the kernel ([093b19c](https://github.com/middag-io/middag-php-wordpress/commit/093b19c61a15b182e7923e116f948a4c89014bc7))
* remove WordPress's CORS headers from the index of a namespace of the REST kernel ([47f3376](https://github.com/middag-io/middag-php-wordpress/commit/47f3376178fa3a07d28303a4b1ad9310072af36e))
* repair missing front rewrite rules at most once per stored rule set ([3da3ac8](https://github.com/middag-io/middag-php-wordpress/commit/3da3ac8ea96d1e5fca0cf2ae78523ce9b6d37b44))
* report the access of the admin, front and REST routes through one merged collection ([232faa7](https://github.com/middag-io/middag-php-wordpress/commit/232faa76f4562034549f6b5d3b130d4bfb51ee45))
* require an explicit nonceOnSafeMethod when a callback that checks CSRF accepts a safe method ([300e72f](https://github.com/middag-io/middag-php-wordpress/commit/300e72f4c473b0c2728eb8250c03aa8fa8212f73))
* resolve a WP_REST_Request action argument to the object of the route callback ([339913e](https://github.com/middag-io/middag-php-wordpress/commit/339913eb95d0e4f564eb4e8043aa9f75ce3d411b))
* schedule the session sweep at boot when no activation did ([8f5b301](https://github.com/middag-io/middag-php-wordpress/commit/8f5b3018f2b52b2e561d0a3a5b68d8fa3b0b3b45))
* send a front route's status as its own status line and skip the canonical redirect for a matched route ([29f8e07](https://github.com/middag-io/middag-php-wordpress/commit/29f8e077af7f7df98cd62ff5661636316d2f2feb))
* send CORS headers on the REST routes of the kernel only from #[Cors] and answer their preflight before authentication ([037a1b3](https://github.com/middag-io/middag-php-wordpress/commit/037a1b3ff667ab79448663df2d7569fa4ae84569))
* serve a public route only when its own rewrite rule matched, through the kernel and the gate ([9d81a1f](https://github.com/middag-io/middag-php-wordpress/commit/9d81a1fef77542a1e358c576063dc64c3c1e8a0f))
* serve the front route addRoute() built, never a later route of the same name ([8c426b4](https://github.com/middag-io/middag-php-wordpress/commit/8c426b4de7e959bc98915bb31d327a21408840ab))
* sweep each product's expired session records daily, scheduled at activation ([d78a1ff](https://github.com/middag-io/middag-php-wordpress/commit/d78a1ffedd66b057183348a3e8f9d79e611cf11f))
* write the session once per outermost handling and rotate it at login and logout ([7b6df10](https://github.com/middag-io/middag-php-wordpress/commit/7b6df10bb0348d74b875ab8b38db62c213bbe800))


### Refactoring

* share the error rendering, the emission and the route approval of the admin entry ([93a8ed2](https://github.com/middag-io/middag-php-wordpress/commit/93a8ed2033e11a1c9d64d30c6ec204c59281df1f))


### Documentation

* cite the over-HTTP and in-process bearer tests for the claim that a confirmed bearer write needs no nonce ([f45034d](https://github.com/middag-io/middag-php-wordpress/commit/f45034dc13c351b655c06aca174ac7bedbeeb0f8))
* close the callback table over the library's own hooks and record the gated Settings and privacy callbacks ([cc52d00](https://github.com/middag-io/middag-php-wordpress/commit/cc52d007889f5c55339826082f0c07f387296a7d))
* complete the consumer impact of front routes, the callback gate and the route access report ([9865e22](https://github.com/middag-io/middag-php-wordpress/commit/9865e222bc075828f094f527802856089bc769d9))
* document the exception decide() throws under an unknown host state ([2f0ea99](https://github.com/middag-io/middag-php-wordpress/commit/2f0ea99b912ac3ff8946f49abdf906cb4fbd4a84))
* keep the README free of a header name the reference check reads as a type ([bdadc66](https://github.com/middag-io/middag-php-wordpress/commit/bdadc663cd508269db91f57f089831a8b22d6474))
* mark the test seams of the session storage's constructor as outside the compatibility promise ([bfa22de](https://github.com/middag-io/middag-php-wordpress/commit/bfa22de06c495b7a010d806946420ab6854d387f))
* name the middag.rest_controller tag for the REST controllers in the lookup list ([a4113f4](https://github.com/middag-io/middag-php-wordpress/commit/a4113f454834dd94b0352bd3d9af81e293db7d98))
* record CORS only with #[Cors] and the preflight before authentication on REST ([dfba24c](https://github.com/middag-io/middag-php-wordpress/commit/dfba24c02575e5b698e26315cd167d58611f9950))
* record that registration refuses a login-only or non-instance REST action and that the compile check reads static actions ([f059360](https://github.com/middag-io/middag-php-wordpress/commit/f0593605b8f6e937c6aded3d54421d1da5d748b9))
* record the ?_envelope and unanswered-path CORS cases, JSONP as WordPress-native and what runs before a REST preflight ([26150cf](https://github.com/middag-io/middag-php-wordpress/commit/26150cf8cf8dccfe68513483050b0644ee2f1120))
* record the explicit link nonce choice, the direct REST routes in the report and the front route a later name cannot replace ([fcb9923](https://github.com/middag-io/middag-php-wordpress/commit/fcb99237c50fc099b31a4c548163867f6b56f06c))
* record the front entry, the callback gate, the route access report and the access kits ([d2f70ab](https://github.com/middag-io/middag-php-wordpress/commit/d2f70ab02742d3f3b99534e2642fb854d8838f4d))
* record the REST, gate and CSRF tests in the decisions and the API stability guide ([4a5e53d](https://github.com/middag-io/middag-php-wordpress/commit/4a5e53dd6679cf0713d9815aca82607e55a726ad))
* record the session and flash guarantees, their tests and the consumer impact ([490e801](https://github.com/middag-io/middag-php-wordpress/commit/490e801314e688db276d1ac5e4414c4af43b0b1f))
* say an application password or bearer write without the nonce is a 403 until the session storage is wired, pinned over HTTP ([dc28b2c](https://github.com/middag-io/middag-php-wordpress/commit/dc28b2cf2ad6d0f7dbe1b6b8df725f4e422c8dce))
* say the kit's string id clause is skipped until the framework kit lets a host declare its id type ([c63c534](https://github.com/middag-io/middag-php-wordpress/commit/c63c534f8a0c78e27de87506fac923bd609dad3b))
* say the sweep removes a row of a session ended in bulk once its token's expiry passes ([ac9d25b](https://github.com/middag-io/middag-php-wordpress/commit/ac9d25b18d82b380711b73f5e147f62cb290d739))
* say uninstall leaves the session rows and how a product removes them ([4c7a52a](https://github.com/middag-io/middag-php-wordpress/commit/4c7a52af0869c22288edf9e1795614567fa6d2cc))
* say which requests the request factory registers with the authenticator ([c87f63f](https://github.com/middag-io/middag-php-wordpress/commit/c87f63fc102c10b03351d8ab7dbb09ef8aa4af25))
* scope the cross-plugin nonce refusal to pages and name the REST proofs of the origin check ([0e985a1](https://github.com/middag-io/middag-php-wordpress/commit/0e985a1d7d0a4a5ff86008bbecf4d964d300a4f7))
* tell consumers a stateless REST write needs no nonce while the capability and the origin check still apply ([191f6ec](https://github.com/middag-io/middag-php-wordpress/commit/191f6ecc8d6670306dd751959efaba6c24919c4f))

## [2.0.0-rc.6](https://github.com/middag-io/middag-php-wordpress/compare/v2.0.0-rc.5...v2.0.0-rc.6) (2026-12-06)


### Bug Fixes

* check the charset of the mysqli connection, not only the configured one ([230518f](https://github.com/middag-io/middag-php-wordpress/commit/230518f019bc96f9997bc92602de64b4f307fbcf))
* count a DDL statement that wpdb reads as a query as zero affected rows ([147c351](https://github.com/middag-io/middag-php-wordpress/commit/147c351cf96d1bb63fd615f24e0511a6e9c10119))
* fall back to what wpdb reports when its mysqli object is not open ([958f66a](https://github.com/middag-io/middag-php-wordpress/commit/958f66ae137310ae2ad20d64a5231bded09ff995))
* keep the affected rows of DML after a dash comment opened by a byte above 0x7F ([ee08f78](https://github.com/middag-io/middag-php-wordpress/commit/ee08f78ddd2aa244bbb6b4b253299e96a7823ab9))
* list the dump directory with scandir(), so a glob metacharacter in its path matches no neighbour ([20e1bac](https://github.com/middag-io/middag-php-wordpress/commit/20e1bacb3bf4030f7d262157ea227eb79ca95a40))
* read a byte above 0x7F as whitespace in the charset SET check ([d103db6](https://github.com/middag-io/middag-php-wordpress/commit/d103db615138e1a95ef161bd5ec6f620f9216712))
* read a quoted condition name of a handler before the charset SET check ([d6ad4f5](https://github.com/middag-io/middag-php-wordpress/commit/d6ad4f570d53426102e18ee8945316d9ad653784))
* read the charset SET list to the end of the SQL, past a semicolon in a skipped executable comment ([9df157d](https://github.com/middag-io/middag-php-wordpress/commit/9df157d45741eed25092f5ccc299b485bd912729))
* read the SET STATEMENT words across the same gap as the charset check ([410e5d3](https://github.com/middag-io/middag-php-wordpress/commit/410e5d38fddf87be7219b81361a94d5130f67e2a))
* refuse a double-quoted charset variable that ANSI_QUOTES reads as a name ([ba2e80d](https://github.com/middag-io/middag-php-wordpress/commit/ba2e80d44c63c9a4ee6eb2f1ad1ae087eff1765a))
* refuse a SET that changes the connection charset in wpdb adapter SQL ([f877db2](https://github.com/middag-io/middag-php-wordpress/commit/f877db2630cfa3799375e21ebca7aa845685f5b9))
* return 0 for DDL even when the server counted the rows it copied ([173a830](https://github.com/middag-io/middag-php-wordpress/commit/173a83096fcb9fbc216487c09970ade762faa319))
* return the affected rows from WpdbConnectionAdapter::execute(), 0 for DDL ([c9bf843](https://github.com/middag-io/middag-php-wordpress/commit/c9bf84390b09587652b960876910fe3d4c7b9802))


### Documentation

* list RENAME and DDL that wpdb answers with a number in the execute() count notes ([6454928](https://github.com/middag-io/middag-php-wordpress/commit/6454928721071f1f0f9040e8cb1ff80b881ba0f4))
* name EXECUTE IMMEDIATE next to PREPARE as a charset change the check cannot see ([13b091d](https://github.com/middag-io/middag-php-wordpress/commit/13b091dc797181ae33259715037d7eb87786cfad))
* name the boundary-word and SET STATEMENT column false positives ([c0c2f8b](https://github.com/middag-io/middag-php-wordpress/commit/c0c2f8b8bda319ba5922c881a26abb93690464ea))
* name the charset SET false positive after a backslash literal ([39311a3](https://github.com/middag-io/middag-php-wordpress/commit/39311a37b8ff007b6572f17292e0aa8298f00c4a))
* name the charset SET refusal and keep a raw wpdb query as the host limit ([ae80a05](https://github.com/middag-io/middag-php-wordpress/commit/ae80a05bcf929677fc184ff46aa2741a10386649))
* name the drop-in limits of the affected-rows count and the charset check ([b8c8cb7](https://github.com/middag-io/middag-php-wordpress/commit/b8c8cb7b90d097d0b171b132ee14c3a78962a033))
* name the PREPARE and EXECUTE IMMEDIATE limit in the charset check docblock ([dec4b02](https://github.com/middag-io/middag-php-wordpress/commit/dec4b0252c0ecc296eb940a18f5ccfe6d5b04583))
* name the SAVEQUERIES count limit and the upsert counts of execute() ([5279af4](https://github.com/middag-io/middag-php-wordpress/commit/5279af437e211f0e98bbd77498d43987e7525630))
* name the version-gated executable comment as an accepted limit of the DDL count ([8db5962](https://github.com/middag-io/middag-php-wordpress/commit/8db5962244f8d970cf20757b7089578de41d6e7b))
* the dump directory check judges group write and other access (& 0027), so a setgid 02750 directory passes ([daa3dd3](https://github.com/middag-io/middag-php-wordpress/commit/daa3dd3a5ba62fb439396bcd6f8832f5a5009681))

## [2.0.0-rc.5](https://github.com/middag-io/middag-php-wordpress/compare/v2.0.0-rc.4...v2.0.0-rc.5) (2026-12-06)


### Features

* run the product's modules at boot step 6 through the framework's module loader ([a5a337a](https://github.com/middag-io/middag-php-wordpress/commit/a5a337a1f6a5a078c22404d4f899d1c3acf23598))
* the admin entry is decided by the kernel's access gate and wired by the library ([7eedbce](https://github.com/middag-io/middag-php-wordpress/commit/7eedbceeab7a54b5ac2ade3485a823e9c8fed3fd))
* WpAccessCheck verifies the admin entry's kernel and gate arguments ([853f65a](https://github.com/middag-io/middag-php-wordpress/commit/853f65a452dd27a91ca09a595a9ea08d83c11a35))


### Bug Fixes

* answer the uniform 404 for a matcher redirect or a foreign route's failure in the admin entry ([ce6d5ec](https://github.com/middag-io/middag-php-wordpress/commit/ce6d5ecd2ad9ed31672b1ff47c323880054a3820))
* bind every admin route to the route base of its page ([32cd08a](https://github.com/middag-io/middag-php-wordpress/commit/32cd08a4e824e4f4e686c221af9df6048f4d9efd))
* bind the kernel's RouteCollection to the router's collection ([b15749a](https://github.com/middag-io/middag-php-wordpress/commit/b15749a4dbb12d8bff204630ff8834aabcf5777d))
* check a container dump directory's configured path as well as its resolved one, and use the path that was checked ([f892150](https://github.com/middag-io/middag-php-wordpress/commit/f8921509b1a0e7f7d4ef29e2f6dc85b8fbfce4f4))
* cite the host entry tag when Kernel::get() reads an id that is not readable ([769cbd5](https://github.com/middag-io/middag-php-wordpress/commit/769cbd54fb5fb2fdd89181c2274cf08fe58ec1de))
* hand the product's bearerTokenCheck to WpAuthenticator at run time ([fc9fa77](https://github.com/middag-io/middag-php-wordpress/commit/fc9fa7783d86ec49b7b5126016b3e0feedd83ba3))
* hold the container dump to a 0750 directory, refuse foreign or open dump files and clear only through the checked directory ([b8d7d12](https://github.com/middag-io/middag-php-wordpress/commit/b8d7d12c49cdebe1e238abcce2a5ef18d4d4159b))
* keep each product's container dumps its own and refuse unsafe dump directory ancestors ([1979d8c](https://github.com/middag-io/middag-php-wordpress/commit/1979d8c11d043298ed9a5c8070c5b1c89e553a3d))
* match an admin request once with the kernel's matcher and run the approved route ([5d56edf](https://github.com/middag-io/middag-php-wordpress/commit/5d56edfa4aba8932fe4002e44d8a699bb756e202))
* never register the hook classes of a module the loader leaves out ([bab8135](https://github.com/middag-io/middag-php-wordpress/commit/bab8135ecb7a905dc158988474353737340705dc))
* read the admin route value as the path it spells ([974aa7f](https://github.com/middag-io/middag-php-wordpress/commit/974aa7f79037947bd1fb556c4b54a30ea0a1ab8c))
* refuse a container dump directory under the temporary directory, an open ancestor or another user's ownership ([519a5da](https://github.com/middag-io/middag-php-wordpress/commit/519a5da799653b407bc62db61a7a1152112a9bf2))
* refuse a facade or hook facade outside the product's facade slot ([37dbc6f](https://github.com/middag-io/middag-php-wordpress/commit/37dbc6f2f1035128824eac33ff3e806e74b46414))
* refuse SQL with parameters whose comments or quotes depend on the connection charset ([43c5d7e](https://github.com/middag-io/middag-php-wordpress/commit/43c5d7e3e442fcccf5361431fdf9fdbda6993d75))
* refuse two mail attachments with one file name ([cb40b43](https://github.com/middag-io/middag-php-wordpress/commit/cb40b43114af697bf0dfb18a10069dcfb20019cc))
* remove the discovered services a module left out owns before the compile ([ef1b858](https://github.com/middag-io/middag-php-wordpress/commit/ef1b8585f3910c4b0fcc661a9eec113b7906d287))
* treat every connection charset not known to be safe as having ASCII trail bytes ([bb6c6b0](https://github.com/middag-io/middag-php-wordpress/commit/bb6c6b0c8bb6e14b0d3c15414d9fe2e22695d811))


### Documentation

* list AdminSupport::currentScript() and the MenuPage capability change in the consumer impact ([48cc270](https://github.com/middag-io/middag-php-wordpress/commit/48cc270e350f55c01bc9dcfeccafedede7f34d31))
* list the one static point WpKernel has today and the Inertia override through services() ([5f72a25](https://github.com/middag-io/middag-php-wordpress/commit/5f72a25c2c5becdd0f9ef697ef9d31a19e3c04e5))
* state that a confirmed bearer still needs a nonce until the host session storage is wired ([565c393](https://github.com/middag-io/middag-php-wordpress/commit/565c39302611bd4d545e316adae92b8cf2c1f2a7))
* the admin entry is coded in WP-007, WP-008 and WP-011, the README and API-STABILITY ([07ea49b](https://github.com/middag-io/middag-php-wordpress/commit/07ea49b3e6ac9130ba3acca1f17744be438a8ec9))

## [2.0.0-rc.4](https://github.com/middag-io/middag-php-wordpress/compare/v2.0.0-rc.3...v2.0.0-rc.4) (2026-12-06)


### Features

* container dump through WpContainerCache with the controls a to e ([6cdcf0d](https://github.com/middag-io/middag-php-wordpress/commit/6cdcf0d1f57e9fb8894b4153a65bedfd8a498430))
* facade loader, product slots at boot and swap that rebinds the facade root ([652aba8](https://github.com/middag-io/middag-php-wordpress/commit/652aba823c724048a91909b9ada98cf76a5477a3))
* failed-boot boundary with a hook snapshot by set, one critical line and an admin-only notice ([9bff476](https://github.com/middag-io/middag-php-wordpress/commit/9bff476a71272344dc0741c5543db5db3d58f5e8))
* host event bridge deviations and WpUserContext narrowing documented, TwoPluginsOneRequestTest, consumer impact in API-STABILITY ([412d3bd](https://github.com/middag-io/middag-php-wordpress/commit/412d3bddc0f276c637a546e69a556b9600c8ea22))
* InertiaRequestListener carries the product's InertiaConfiguration, shared props are SharedPropsProviderInterface services, InertiaAdapter returns responses for the recorded main request only ([5ad2c50](https://github.com/middag-io/middag-php-wordpress/commit/5ad2c5068d485ba204b66d726c570231029b8e27))
* library version guard at boot step 2 with WpLibraryVersionNotice as the site's notice channel ([8d661e2](https://github.com/middag-io/middag-php-wordpress/commit/8d661e2504d52d6729aeb9d5df28e97349c86355))
* plugin schema through dbDelta; wpdb adapter refuses unsafe identifiers ([cf4062d](https://github.com/middag-io/middag-php-wordpress/commit/cf4062dce259367feede197a5aba6e42362137ea))
* product kernel on WpKernel with WpProductOptions and the lifecycle entries ([9913e32](https://github.com/middag-io/middag-php-wordpress/commit/9913e3297c7ce2aad0a64581820a7001c22f5f60))
* the kernel's access gate decides over WpAuthenticator, WpCapabilityChecker and WpNonceVerifier; AbstractWpController carries no access member; #[Nonce], NonceDeclaration and CsrfGuard removed (WP-001, WP-004, WP-008) ([f4f211b](https://github.com/middag-io/middag-php-wordpress/commit/f4f211b41ace46c8364a0d9c8970c5eb608f5408))
* the product overrides the InertiaConfiguration definition in services(), proven by a kernel test ([87b0327](https://github.com/middag-io/middag-php-wordpress/commit/87b03272db17619f8838485392f890deeb72eb52))
* WpBootstrap binds the ports that exist and the runtime kits run on the five common pieces ([5c2addf](https://github.com/middag-io/middag-php-wordpress/commit/5c2addf794909b4a966e3721a22e63e4b211fe83))
* WpBootstrap builds the host component context from the component name and the plugin file ([462239e](https://github.com/middag-io/middag-php-wordpress/commit/462239e35dad0af61792ca9e2411d57a32c7f11b))
* WpdbSqlDialect quotes identifiers as Doctrine MySQLPlatform does ([1d9beb1](https://github.com/middag-io/middag-php-wordpress/commit/1d9beb1953bd2116e39ecc3e73a8f86a5af9308b))
* WpdbSqlDialect::quoteIdentifier quotes with backticks and refuses names outside the grammar ([689bcc8](https://github.com/middag-io/middag-php-wordpress/commit/689bcc88f734377b48a35578285082b06fec9be3))
* WpDebug, WpErrorLogLogger and a trace formatter without arguments ([c0b7222](https://github.com/middag-io/middag-php-wordpress/commit/c0b72223dcc334edcac7900317a969279e59babf))
* WpFacadeLoader refuses a facade on the default slot through AbstractFacade::slotOf(), FacadeSlotBootTest ([9020c70](https://github.com/middag-io/middag-php-wordpress/commit/9020c7013a72020c962f68c2996df9b37bddf6e2))
* WpObjectCacheAdapter over the object cache or transients ([b34409d](https://github.com/middag-io/middag-php-wordpress/commit/b34409d9760fc3f226b5633f7e15612277840b6f))
* WpRequestFactory builds the Symfony request from WordPress state ([411ac89](https://github.com/middag-io/middag-php-wordpress/commit/411ac894c9eed901e9a5515e33e5bd19f6fbda49))


### Bug Fixes

* a client method override header wins over _method ([50e03ab](https://github.com/middag-io/middag-php-wordpress/commit/50e03ab621f13ca9963c14ae460a60ccce5719e3))
* allow only addListener and addSubscriber on the event dispatcher in the access check ([4afcad6](https://github.com/middag-io/middag-php-wordpress/commit/4afcad6d624c93d282a3be8b11110da41a8d276a))
* CI allowlists the framework runtime closure and the suites pass on PHP 8.6 and real WordPress ([5396df8](https://github.com/middag-io/middag-php-wordpress/commit/5396df8cf41ec3aaa8972e107bec19dddaa921cc))
* **deps:** cap middag-io/framework below 2.0.0-rc.10 ([f237746](https://github.com/middag-io/middag-php-wordpress/commit/f237746dd14082e9cce53bba07bb92ff49b65962))
* escape class names and Unicode line separators in log lines ([44a4f00](https://github.com/middag-io/middag-php-wordpress/commit/44a4f00028f647ff155cee9bf398f6faef069d28))
* fail the boot when a product pass detaches the access listener after removing ([31a384f](https://github.com/middag-io/middag-php-wordpress/commit/31a384fcaa80df5e272bb71f1e9e79f2eaffe9d4))
* forRoute() applies the dispatched method; the admin registrar no longer writes the server bag ([002e074](https://github.com/middag-io/middag-php-wordpress/commit/002e0742a0e1e272f5d0f16a12f6ad3c5e45c4aa))
* inline escaped literals in the wpdb adapter instead of calling wpdb::prepare() ([838fe38](https://github.com/middag-io/middag-php-wordpress/commit/838fe388f9bb3e37952c2aa386a54fec74be7d38))
* integer display widths are not a type change; trace tests under a production php.ini ([28432fa](https://github.com/middag-io/middag-php-wordpress/commit/28432fa0429ca274688349172f2d271c1d9a041c))
* keep a placeholder next to a quote a bound value in the wpdb adapter ([48a08ab](https://github.com/middag-io/middag-php-wordpress/commit/48a08ab2522024956ea53ccf642789dbc1ed503c))
* method override and forwarded headers per request in WpRequestFactory ([8001921](https://github.com/middag-io/middag-php-wordpress/commit/8001921e7c093d9cdbfcc78f9ef4fe0f6b6c3aab))
* PublicRouteRegistrar::register() hooks no dispatcher, so the kernel's handle() runs a matched front route once ([f01aace](https://github.com/middag-io/middag-php-wordpress/commit/f01aace40886ea34cb4aa57650d84364489c21ba))
* refuse a backslash inside a quoted run of SQL with parameters in the wpdb adapter ([b6eba40](https://github.com/middag-io/middag-php-wordpress/commit/b6eba40d84f5487bc9b7df5edb468b8d59100e09))
* refuse a mail header name that wp_mail() would split on a colon ([55c2a68](https://github.com/middag-io/middag-php-wordpress/commit/55c2a689600d0fb53e5d4e4cd210abc1ff9158c3))
* refuse a trailing newline in the table prefix; document ABSOLUTE_URL and the required prefix ([78e33b6](https://github.com/middag-io/middag-php-wordpress/commit/78e33b6ed34d06f823981447b0f0e753ad8b57a9))
* refuse dispatcher calls and access constructor arguments that are not a positional list in the access check ([b224008](https://github.com/middag-io/middag-php-wordpress/commit/b224008972dcbf908a5551aa04a5e9624f13478b))
* refuse SET STATEMENT in wpdb adapter SQL ([2f9df2e](https://github.com/middag-io/middag-php-wordpress/commit/2f9df2e2d2d510e62826dd33be5d45f1f8d8714d))
* restore the percent signs and bind floats as DOUBLE in the wpdb adapter ([4bca90f](https://github.com/middag-io/middag-php-wordpress/commit/4bca90f8f2ae33c7becb6d7ac0d200d1a220a3c9))
* SQL identifiers capped at 64 characters, echoed truncated ([3651228](https://github.com/middag-io/middag-php-wordpress/commit/365122834e99f2bfa9be6a0034a452707b6d5a36))
* the router's default context comes from the stored siteurl ([e53b558](https://github.com/middag-io/middag-php-wordpress/commit/e53b5586f4771959dc800f3b438ec85f27ce8182))
* the WordPress access check reads the compiled gate after the framework access configuration ([9a44ae7](https://github.com/middag-io/middag-php-wordpress/commit/9a44ae751ceebd1d6b2a2f2a367940e8846ca82f))
* the WordPress access check runs on the compiled container, after every compiler pass ([61e14fc](https://github.com/middag-io/middag-php-wordpress/commit/61e14fcd83f407fb7661cdd04877bfc95f4340c7))
* WpBootstrap fails the boot closed when an access port is unbound ([584db5c](https://github.com/middag-io/middag-php-wordpress/commit/584db5c44d91075d76aee241b8a68185baa4dec4))
* WpdbConnectionAdapter binds no placeholder inside an SQL comment ([0f48db2](https://github.com/middag-io/middag-php-wordpress/commit/0f48db28a79bc1c39bd5784945ad787607d88f9f))
* WpdbConnectionAdapter passes every percent sign to wpdb::prepare() doubled ([adf7c16](https://github.com/middag-io/middag-php-wordpress/commit/adf7c1639a3edd84a466c8c01523569b7f000c2d))
* WpdbSqlDialect quotes one identifier segment, never a dotted path, as the framework MysqlSqlDialect does ([6f5f8a1](https://github.com/middag-io/middag-php-wordpress/commit/6f5f8a107b6364a3de1414d99fec097d276a1514))
* WpKernel::handle() dispatches the front entry and refuses admin_init explicitly ([c471cfd](https://github.com/middag-io/middag-php-wordpress/commit/c471cfd0c755911ad0b1c9a136fb1ce45d1b59dd))
* WpMailTransport quotes display names and refuses a comma in a Reply-To, Cc or Bcc name ([1b9b77f](https://github.com/middag-io/middag-php-wordpress/commit/1b9b77f74b0a27f513e2120dcd77ee7340e59dcf))
* WpMailTransport refuses addresses wp_mail() would split and a second From ([e9c2680](https://github.com/middag-io/middag-php-wordpress/commit/e9c2680229b26ddcae150eace03782461e55c380))
* WpMailTransport refuses Return-Path and Resent-* headers and a From name wp_mail() cannot parse ([9f5d5af](https://github.com/middag-io/middag-php-wordpress/commit/9f5d5afccf56b15efe4ba78179cf317030bc89d1))
* WpTranslator probes the catalogue through the public translation API, never translate_entry() ([805b0ba](https://github.com/middag-io/middag-php-wordpress/commit/805b0ba6a871ceb3053cc0e61ffc9cca561a7229))


### Refactoring

* boot sequence and cold build on private-by-default containers with locators ([e08f3c9](https://github.com/middag-io/middag-php-wordpress/commit/e08f3c9cd8bad4f6045c7b39f1ecd194947134f7))
* hook classes register as services with the product's hook manager (framework rc.11 HookRegisterInterface) ([0965e23](https://github.com/middag-io/middag-php-wordpress/commit/0965e23d2c8901c7beb05ae78cfdc44a9cc6fe01))
* mail goes through WpMailTransport under Symfony's Mailer and EmailTemplateBuilder; EmailSender, EmailTemplate, WpMailer and MailSupport removed (WP-012 items 4-13) ([1830876](https://github.com/middag-io/middag-php-wordpress/commit/18308767b2e6bbfd0b6e228ef2e0ab2436e6d46f))
* the admin entry handles the factory's Request through the product's Symfony kernel; WpHttpKernel and the PSR-7 hop removed (WP-007 rule 7) ([d802026](https://github.com/middag-io/middag-php-wordpress/commit/d802026474b09f67b8e37362de5d5e72b57a40ac))
* the library version transient uses the neutral middaglib marker ([e8dc5b5](https://github.com/middag-io/middag-php-wordpress/commit/e8dc5b51071313f3f4ed2f9862d9e70ed39d45b1))
* WpBootstrap is a readonly class ([e505030](https://github.com/middag-io/middag-php-wordpress/commit/e5050301ea5eb55d109b966f02bb0390f7ac8c2c))
* WpBootstrap takes the product table prefix and refuses an empty one ([544629b](https://github.com/middag-io/middag-php-wordpress/commit/544629bc38c2407eb953626f338af26b3d81e0c9))
* WpRouter on the common adapter router surface ([0ae2dd0](https://github.com/middag-io/middag-php-wordpress/commit/0ae2dd06f87b4ccd9b27c1431d8d28b55579a3fc))
* WpTranslator implements the Symfony Contracts translator and the framework probe over the product text domain (WP-012 items 29-37) ([dca463c](https://github.com/middag-io/middag-php-wordpress/commit/dca463c0f9ef8a7b3b6e3aed6d821fca444d8a10))


### Documentation

* cite WP-012 decision rules by rule number in source, tests and the ADR ([4379e0a](https://github.com/middag-io/middag-php-wordpress/commit/4379e0a3d7f9d96ea38ff88ab45533aa658d22fb))
* class-level routes contribute only path and name prefixes ([0d396c7](https://github.com/middag-io/middag-php-wordpress/commit/0d396c74d66fe8f7ad9a2f6dfe1e4adec883e588))
* mark the public route matched_rule check as planned and document the template_redirect front entry ([c14e5a5](https://github.com/middag-io/middag-php-wordpress/commit/c14e5a5055c6dd569b5440a794eb361b2b91b9b4))
* stability list, routing and identifier rules; pre-2.0 wording removed ([f71a441](https://github.com/middag-io/middag-php-wordpress/commit/f71a44172d43c0b710e42ef5b09a5713c881ef9b))

## [2.0.0-rc.3](https://github.com/middag-io/middag-php-wordpress/compare/v2.0.0-rc.2...v2.0.0-rc.3) (2026-12-03)


### Bug Fixes

* report a key without translation as missing in WpTranslator::has() ([ea6cb52](https://github.com/middag-io/middag-php-wordpress/commit/ea6cb529b361db43077512c135c88cd9a925b140))


### Documentation

* add UPGRADING.md with the clean cut at 2.0.0 ([7180d55](https://github.com/middag-io/middag-php-wordpress/commit/7180d55a3b2adf1e921a53c5e3585dc889f5ba21))
* align the release rule, the doctor report and the host version rule with the hub ([11f9dd4](https://github.com/middag-io/middag-php-wordpress/commit/11f9dd48c05e2e7b82810832f33559c03a76deea))
* name WpBootstrap, WpTranslator and PrivacyRegistrar as public composition roots ([dba24f3](https://github.com/middag-io/middag-php-wordpress/commit/dba24f3fc9ac84380256355c35c57d7ce3830fda))
* state the WordPress support window, the one library copy per process and the maintenance terms ([e0440b8](https://github.com/middag-io/middag-php-wordpress/commit/e0440b826c6f275033f1d2679f467fbd6d1c40c9))

## [2.0.0-rc.2](https://github.com/middag-io/middag-php-wordpress/compare/v2.0.0-rc.1...v2.0.0-rc.2) (2026-12-02)


### Features

* admin page mutations need the component nonce by default ([4268567](https://github.com/middag-io/middag-php-wordpress/commit/4268567fe84a4635fbc6e904f720a76220360576))
* CSRF on by default for admin pages and the adapter exception family ([4518688](https://github.com/middag-io/middag-php-wordpress/commit/451868845fcf0f34e40a66cae0abad4e9edc2ac7))
* every adapter exception extends WordPressAdapterException, rooted in the framework infrastructure exception ([65df595](https://github.com/middag-io/middag-php-wordpress/commit/65df59515733f652b511f9a4499df17282cd671b))


### Bug Fixes

* #[Nonce] is resolved along the controller's path, so an inherited or trait nonce protects an override or a child that declares none ([209b5a4](https://github.com/middag-io/middag-php-wordpress/commit/209b5a48f4c7ac64ff0843ea65c323f127c5eb28))
* a #[Middleware] declared on a base controller now runs for its subclasses, and one on an interface is refused ([5bbaddd](https://github.com/middag-io/middag-php-wordpress/commit/5bbaddd0fd93ccd8e4618e4ae8e4cfd5b641e054))
* a #[Middleware] is deduplicated by its arguments, so a differing declaration of the same class still runs ([8f1c6df](https://github.com/middag-io/middag-php-wordpress/commit/8f1c6dfc97bc101dc9209f68e71e2556f38a1459))
* a #[Nonce] on an implemented interface is refused, as #[Auth] and #[Middleware] are ([e211fd7](https://github.com/middag-io/middag-php-wordpress/commit/e211fd75f7b6afdf2ada4fab27f00c40d70e6dcf))
* a concrete class opt-out no longer beats a protective method, each #[Auth] keeps its own instance id, and middleware is deduplicated by id ([c8b8eda](https://github.com/middag-io/middag-php-wordpress/commit/c8b8eda2668481e094707f34a2ae30f3b7554cdd))
* a method rewritten over a trait method counts as the concrete class's own, and the admin kernel ignores inherited, trait and aliased #[Nonce] opt-outs ([7430adb](https://github.com/middag-io/middag-php-wordpress/commit/7430adbc557476657fc6724095ba9ba1ed55d044))
* a REST #[Auth] now merges every declaration on the path, and an opt-out counts only in the concrete class body ([c6e602d](https://github.com/middag-io/middag-php-wordpress/commit/c6e602d0ca93acf59cf6eba8aba91aaaf73660cb))
* an inherited #[Auth(login: false)] no longer opens a route ([3741c4d](https://github.com/middag-io/middag-php-wordpress/commit/3741c4dae5ed20049dc071422cf69d5376c7e7ac))
* an inherited or trait #[Nonce(require: false)] is ignored, and a POST overridden to a safe method still needs the nonce ([8b6333f](https://github.com/middag-io/middag-php-wordpress/commit/8b6333f7bc1c54bbbe50fa66b5f26c0564fb2813))
* answer false for a capability the connection adapter does not know ([ad4bc95](https://github.com/middag-io/middag-php-wordpress/commit/ad4bc955d316db54edc8065d5676044a27caa304))
* bind named SQL parameters by placeholder, surface fetch errors and nest transactions with savepoints ([cdb88f2](https://github.com/middag-io/middag-php-wordpress/commit/cdb88f2cad675d2aa81b92b92957d7580c57bf8f))
* check a requirement without a declaration globally and accept a zero object id ([9bbdf1d](https://github.com/middag-io/middag-php-wordpress/commit/9bbdf1d6767aec23d60c54f40f2dad1ea5a3fcf0))
* check admin CSRF on the method the kernel sees ([80eb886](https://github.com/middag-io/middag-php-wordpress/commit/80eb8866dbf161cf23c5d03d4f1e4c2cdfa276da))
* check auth requirements against their declaration scope on WordPress ([12bd2db](https://github.com/middag-io/middag-php-wordpress/commit/12bd2db25f557c15d951ca336c06a92cc4fa4cc1))
* emit repeated response headers as separate lines instead of replacing them ([0b07836](https://github.com/middag-io/middag-php-wordpress/commit/0b07836875fca50a45e0e9813a958edac20d3f57))
* only GET, HEAD and OPTIONS skip the admin nonce, and an invalid method override is answered with 403 ([fec7cab](https://github.com/middag-io/middag-php-wordpress/commit/fec7cab0c3d047145e18c31fb557fa6b5aee5721))
* require the packages src/ imports and guard against undeclared imports ([163afa6](https://github.com/middag-io/middag-php-wordpress/commit/163afa68df3b211e8167117d0b0c490cc27894f7))
* resolve the REST #[Auth] on overridden methods, traits and ancestors, and refuse it on interfaces ([bb05da5](https://github.com/middag-io/middag-php-wordpress/commit/bb05da501b2d0dc2afde18d7dfe0a6c2d9ab0a7f))
* REST controllers inherit the class-level #[Auth] and #[Middleware] of their parents ([4492c59](https://github.com/middag-io/middag-php-wordpress/commit/4492c59b09c508add524adfe7b3ed78ce8c189c6))
* sanitize the output of shortcodes registered by the adapter ([ddc28a2](https://github.com/middag-io/middag-php-wordpress/commit/ddc28a24f667b2338dc8aad85c7324df01d002a2))
* the admin kernel refuses #[Auth] on a controller outside the adapter base ([5df44f7](https://github.com/middag-io/middag-php-wordpress/commit/5df44f71b66d10a4ab9dab1f538f30cedf631764))
* the imperative REST registrar refuses a controller that declares #[Auth] ([e20256a](https://github.com/middag-io/middag-php-wordpress/commit/e20256a4d478bb2ae188c728c9f8d6c77ff48c03))
* the shared row lock uses LOCK IN SHARE MODE, which MariaDB also accepts ([e638123](https://github.com/middag-io/middag-php-wordpress/commit/e638123568fc3b7cf704c5ae71d1ca792133fee1))


### Refactoring

* keep the WooCommerce order and product references internal ([f02a221](https://github.com/middag-io/middag-php-wordpress/commit/f02a221c67370f60886b4b5cb83200cb489a32f6))
* rename CapabilityInterface to CapabilityEnumInterface ([f8307aa](https://github.com/middag-io/middag-php-wordpress/commit/f8307aaee8d4f56323eee47d26d645e8a53e85cc))
* rename Persistence\QueryBuilder to PostQueryBuilder ([6973c24](https://github.com/middag-io/middag-php-wordpress/commit/6973c24ac316f55cdbf65773e17b40a93beadc68))
* the post repository is a final host wrapper, as no consumer extends it ([02cc031](https://github.com/middag-io/middag-php-wordpress/commit/02cc031b944927a860d64c2d2a8ba61b7e97468b))


### Documentation

* declare MySQL and MariaDB as the supported databases ([55ad050](https://github.com/middag-io/middag-php-wordpress/commit/55ad0500f03f42349aadf0d9fe04bba9e03ebf89))
* describe the two REST registrars as permanent ([2f7bbe7](https://github.com/middag-io/middag-php-wordpress/commit/2f7bbe737cdbed631326c165a01709f34780960a))
* state the extension points, the second tier of host wrappers, parameter names and the enum kinds ([2bc273e](https://github.com/middag-io/middag-php-wordpress/commit/2bc273e8eed1372812b7c166c4ed62918320c4e3))
* state what the WP-Cron driver guarantees on its own ([d6f0772](https://github.com/middag-io/middag-php-wordpress/commit/d6f077275e250209defe7a72a0a08e6d884b0e04))
* the interface refusal helper names #[Nonce] too ([d1821f6](https://github.com/middag-io/middag-php-wordpress/commit/d1821f690c37b11af5aaa26f43adf9f3f2c32159))
* use neutral wording in docblocks and drop the brand label from log messages ([635bba8](https://github.com/middag-io/middag-php-wordpress/commit/635bba83ee911529c4aa5e6dbbd02e47871d59ec))

## [2.0.0-rc.1](https://github.com/middag-io/middag-php-wordpress/compare/v1.19.0...v2.0.0-rc.1) (2026-11-25)


### Documentation

* name the locked, highest and lowest CI cells in the README ([dab5c28](https://github.com/middag-io/middag-php-wordpress/commit/dab5c2896204fe1d9e3bb7cc30cb1c868ce0af90))


### Miscellaneous

* cut the first 2.0 release candidate ([78bd166](https://github.com/middag-io/middag-php-wordpress/commit/78bd166831b0dcf9462895404edb2d808df72215))

### Consumer impact

- No PHP API change since 1.19.0: `src/` is that of 1.19.0.
- Requires `middag-io/framework ^2.0.0-rc.1` (it was `^1.22`). Apply the framework consumer impact entries from 1.22 to 1.25.1: the last breaking ones are 1.23.0 (`SchemaBuilderAdapterInterface::indexExistsOnColumns()` added, `IndexIntrospectionInterface` removed) and 1.24.0 (flashed errors are `FormErrors`/`FormErrorBags` value objects, validation errors use the ui `FieldMessage` form, through `middag-io/ui` 1.14).
- This is a release candidate. Composer installs it only when the root project allows the `rc` stability (for example `minimum-stability: dev` with `prefer-stable: true`) and the constraint names it, such as `^2.0.0-rc.1`. A root that does not allow prereleases stays on 1.x until 2.0.0.
- 2.0.0 is the first supported release, and the cut from the unsupported 1.x line is clean: there is no deprecation cycle. A 1.x consumer applies the consumer impact entries of this changelog up to 1.19.0; the last breaking one is 1.18.0 (`csrfToken` renamed to `csrf_token`).
- Depend only on `@api` types, as `API-STABILITY.md` states, and require `middag-io/wordpress` with `^2.0` once 2.0.0 is final.
- From this candidate the version family is frozen: until 2.0.0 only fixes land, released as `2.0.0-rc.N`.

## [1.19.0](https://github.com/middag-io/middag-php-wordpress/compare/v1.18.2...v1.19.0) (2026-11-24)


### Features

* support PHP 8.6 ([33207d1](https://github.com/middag-io/middag-php-wordpress/commit/33207d19a548bf4e8b23011ff821a113cc1c7890))

### Consumer impact

- None; PHP 8.6 is now tested. The supported range is PHP 8.3 to 8.6, and the floor stays PHP 8.3.

## [1.18.2](https://github.com/middag-io/middag-php-wordpress/compare/v1.18.1...v1.18.2) (2026-11-23)


### Documentation

* match the README framework range to 1.22 ([cc6c34f](https://github.com/middag-io/middag-php-wordpress/commit/cc6c34fdfc517541e426a17ee492fdaac061a3ae))

### Consumer impact

- None. This release only changes the README; no code, API or dependency range changed.

## [1.18.1](https://github.com/middag-io/middag-php-wordpress/compare/v1.18.0...v1.18.1) (2026-11-23)


### Documentation

* add enum evolution policy to API-STABILITY ([4e02189](https://github.com/middag-io/middag-php-wordpress/commit/4e02189f9c27c0e75f1570b92fb2d439f6e81da8))

## [1.18.0](https://github.com/middag-io/middag-php-wordpress/compare/v1.17.1...v1.18.0) (2026-11-23)


### Bug Fixes

* share the CSRF nonce as csrf_token ([c9b84e2](https://github.com/middag-io/middag-php-wordpress/commit/c9b84e25aed7cc55aa07eccb9c772d5982195a91))


### Documentation

* document one option group per settings tab ([3e592c7](https://github.com/middag-io/middag-php-wordpress/commit/3e592c713c4118b9e2177da978382364cd8fa09f))

### Consumer impact

The shared prop `csrfToken` is renamed to `csrf_token`, with no alias: clients reading `props.csrfToken` must read `props.csrf_token`, and callers that override the nonce must pass `csrf_token`. Register settings tabs with one option group per tab (documented on `SettingsPageRegistrar`).

## [1.17.1](https://github.com/middag-io/middag-php-wordpress/compare/v1.17.0...v1.17.1) (2026-11-23)


### Documentation

* match the README framework range and the shared-MAJOR family ([1dc6034](https://github.com/middag-io/middag-php-wordpress/commit/1dc6034b0e2b5c27f2531d7f2fa388d9e13ba65a))

### Consumer impact

No consumer impact: documentation-only release.

## [1.17.0](https://github.com/middag-io/middag-php-wordpress/compare/v1.16.2...v1.17.0) (2026-11-23)


### Features

* let SettingsPageRegistrar construct without the internal registrar ([8ba4520](https://github.com/middag-io/middag-php-wordpress/commit/8ba4520abcdbcf9b4064bcfe6793217722bf7d12))


### Bug Fixes

* meta update, table prefix, hook path and event payload bugs ([f17418d](https://github.com/middag-io/middag-php-wordpress/commit/f17418d30b81971ca24e2aa453ce120fd3496377))

### Consumer impact

`SettingsPageRegistrar` can now be constructed without an argument. Record helpers apply the table prefix, `MetaSupport::update()` accepts a new key, `HookRegistrar` normalises directory and namespace separators (a namespace containing `/` throws `HookRegistrationException`), and `WpHostEventBridge::dispatch()` accepts an associative payload (keys are ignored). No action is needed from consumers.

## [1.16.2](https://github.com/middag-io/middag-php-wordpress/compare/v1.16.1...v1.16.2) (2026-11-23)


### Documentation

* align SECURITY.md with the uniform policy text ([81de038](https://github.com/middag-io/middag-php-wordpress/commit/81de0383d11cb79ac5478fa42473de5a5f89504f))
* apply the version-family support policy ([3acc59a](https://github.com/middag-io/middag-php-wordpress/commit/3acc59ab48346d8bc5c9493c470d484c565df9a3))
* describe the CI platform pin accurately in the README ([714eed0](https://github.com/middag-io/middag-php-wordpress/commit/714eed00b2347d7595ee56f14584292378078cb4))
* drop internal references from AGENTS.md ([6e44876](https://github.com/middag-io/middag-php-wordpress/commit/6e44876440abc7d666a4c147eb08a97d6d600132))
* state the 3.0 platform floor intent ([af8e4da](https://github.com/middag-io/middag-php-wordpress/commit/af8e4da48ee858b7e29522ff94805fbb0883be62))

### Consumer impact

No consumer impact: documentation only (SECURITY.md and policy text, README and AGENTS.md wording, API stability wording). No runtime change.

## [1.16.1](https://github.com/middag-io/middag-php-wordpress/compare/v1.16.0...v1.16.1) (2026-11-23)


### Documentation

* point the security contact to security@middag.io ([fd7e056](https://github.com/middag-io/middag-php-wordpress/commit/fd7e05690849bce6e5b970b130dfcddfe67eb382))

### Consumer impact

No consumer impact: documentation-only release.

## [1.16.0](https://github.com/middag-io/middag-php-wordpress/compare/v1.15.1...v1.16.0) (2026-11-16)


### Features

* add a boot report and a WP-CLI doctor command ([270ac24](https://github.com/middag-io/middag-php-wordpress/commit/270ac244bbc7d4830c3a7b239c0a664c896bdfe1))
* report the autoloader a package bootstrap chose ([bc9f8f5](https://github.com/middag-io/middag-php-wordpress/commit/bc9f8f5a98b12b08f62426d57cf489931773abff))


### Bug Fixes

* fail closed on the REST #[Auth] permission edge cases ([54aaa6d](https://github.com/middag-io/middag-php-wordpress/commit/54aaa6d993489bbb1b14e237bfc92f07f028acba))
* reject the logged-out user in the REST controller permission callbacks ([e91939b](https://github.com/middag-io/middag-php-wordpress/commit/e91939b8a9ce76e691c7a6096c25d83153d9d921))


### Documentation

* align the README framework range with composer.json ([0e7ba73](https://github.com/middag-io/middag-php-wordpress/commit/0e7ba73285b83da05c3c4e20c7b9828fcd33b48a))
* list the Diagnostics types in the API-STABILITY public surface ([a0c6b7b](https://github.com/middag-io/middag-php-wordpress/commit/a0c6b7b191b758fbde12f48b8a882f54a2530848))
* state the fail-closed rules of the REST #[Auth] check ([354cd5f](https://github.com/middag-io/middag-php-wordpress/commit/354cd5f9cea7a39740ef478c733f30463b7d64d8))
* write API-STABILITY for 2.0.0 and list the public surface ([8f51bcd](https://github.com/middag-io/middag-php-wordpress/commit/8f51bcd222246cc76af9b9fa0f52ef0f241ef6ad))

## [1.15.1](https://github.com/middag-io/middag-php-wordpress/compare/v1.15.0...v1.15.1) (2026-11-16)


### Documentation

* add help and status to the README and align API-STABILITY wording ([875df58](https://github.com/middag-io/middag-php-wordpress/commit/875df580ffce95e43506c93a4f9411e50c6da72a))

## [1.15.0](https://github.com/middag-io/middag-php-wordpress/compare/v1.14.0...v1.15.0) (2026-11-16)


### Features

* **config:** give every adapter default the neutral middaglib marker ([1dcbae6](https://github.com/middag-io/middag-php-wordpress/commit/1dcbae6d1c03cc67d04c9cb74339567f9bf1ac92)), closes [#68](https://github.com/middag-io/middag-php-wordpress/issues/68)
* **deps:** drop the unused firebase/php-jwt requirement ([efafbee](https://github.com/middag-io/middag-php-wordpress/commit/efafbee35fe4b96fdec8b3f5a1e0c6fd5030d39a)), closes [#67](https://github.com/middag-io/middag-php-wordpress/issues/67)
* **http:** enforce every #[Auth] capability on the REST surface ([daf31c8](https://github.com/middag-io/middag-php-wordpress/commit/daf31c81aa5077ca4108579d1d1e15b5a63a9bc1)), closes [#69](https://github.com/middag-io/middag-php-wordpress/issues/69)
* PHP 8.3 platform, neutral defaults and the REST capability rule ([f468a5b](https://github.com/middag-io/middag-php-wordpress/commit/f468a5bb3c4b23a04e3b5f25ecdbc206a59ea670))
* raise the platform to PHP 8.3, 8.4 and 8.5 ([bbbee73](https://github.com/middag-io/middag-php-wordpress/commit/bbbee73726fa2c82378e7267921b085cc7b70b4e)), closes [#83](https://github.com/middag-io/middag-php-wordpress/issues/83)
* **support:** take the CacheSupportPsr16 group prefix as an argument ([ce9cf15](https://github.com/middag-io/middag-php-wordpress/commit/ce9cf15b6c86b9d74049e00f344d88319c542601))


### Refactoring

* apply the PHP 8.3 Rector set ([5dc4f31](https://github.com/middag-io/middag-php-wordpress/commit/5dc4f314a9061c275c00ba3a2b41915fa009edb2))


### Documentation

* align versioning docs with the version family ([13b8992](https://github.com/middag-io/middag-php-wordpress/commit/13b89928529fe6489a123c41d6dade07f836f72f))
* **decisions:** rewrite WP-001/WP-002 as architecture decisions; add WP-003 ([d3f396e](https://github.com/middag-io/middag-php-wordpress/commit/d3f396eb2cc60e58ad7fcca1ac217b6ab7c42bdb))
* drop internal record ids from the repo text ([878a17b](https://github.com/middag-io/middag-php-wordpress/commit/878a17b21e4eb0ce320e97f931fa8cbc37242714))
* drop pre-v2 deadline text ([0b5e5d0](https://github.com/middag-io/middag-php-wordpress/commit/0b5e5d002a79d3296210a13595bb3ba8c71acf88))
* **http:** drop the stale Router and adminUrl() references ([d5eeb5f](https://github.com/middag-io/middag-php-wordpress/commit/d5eeb5f5b755d6ffc8408a0f05c5288abac2eb14)), closes [#70](https://github.com/middag-io/middag-php-wordpress/issues/70)
* point the architecture copies to docs.middag.dev ([a48cb09](https://github.com/middag-io/middag-php-wordpress/commit/a48cb09dbd0ee6e2d35000bd2632dbed6b82a2a2))
* tighten the 1.x break rule and the window notes ([3eeea5e](https://github.com/middag-io/middag-php-wordpress/commit/3eeea5e00d9c8899f30256b8c2cf14b55caab2c4))

## [1.14.0](https://github.com/middag-io/middag-php-wordpress/compare/v1.13.0...v1.14.0) (2026-09-01)


### ⚠ BREAKING CHANGES

* **hook:** HookRegistrar::__construct no longer takes $hookNamespace and $hookDir. Pass $hookPaths as ['Acme\\Plugin\\Hook\\' => '/abs/path'].

### Bug Fixes

* **hook:** discover hooks by interface across multiple roots ([017d6a5](https://github.com/middag-io/middag-php-wordpress/commit/017d6a566b7a99d0cfc747a06ed44ac51c2ada97))

## [1.13.0](https://github.com/middag-io/middag-php-wordpress/compare/v1.12.0...v1.13.0) (2026-08-28)


### ⚠ BREAKING CHANGES

* **config:** neutral default prefix in WpConfigResolver; the consumer supplies its own brand

### Bug Fixes

* **ci:** replace the removed PHPUNIT_120 rector set with composer-based detection ([ff33874](https://github.com/middag-io/middag-php-wordpress/commit/ff33874e82dd4fd3771b7ca9ec63f5c00f9c82ae))
* **config:** neutral default prefix in WpConfigResolver; the consumer supplies its own brand ([2a36b9c](https://github.com/middag-io/middag-php-wordpress/commit/2a36b9c35d6e9aec51842d37c04532b5bc21340e))


### Documentation

* canonical AGENTS.md, CLAUDE.md symlink ([7113f37](https://github.com/middag-io/middag-php-wordpress/commit/7113f37337555e3636d06e4baee4d3e330807041))


### Miscellaneous

* force minor release 1.13.0 ([#59](https://github.com/middag-io/middag-php-wordpress/issues/59)) ([ea9a60d](https://github.com/middag-io/middag-php-wordpress/commit/ea9a60dbe73fc76c362aae9195086c9ce43befbe))

## [1.12.0](https://github.com/middag-io/middag-php-wordpress/compare/v1.11.1...v1.12.0) (2026-07-29)


### Features

* **persistence:** WpdbConditionCompiler drops the verbatim operator branch ([09d5603](https://github.com/middag-io/middag-php-wordpress/commit/09d5603a2e84a1d1663ee1cb024270fd6a83eb4d))
* **persistence:** WpdbConditionCompiler drops the verbatim operator branch, second step ([5d8ce8a](https://github.com/middag-io/middag-php-wordpress/commit/5d8ce8af1ad7410a947fab3ae4b0dbebef85fd7c))


### Miscellaneous

* **build:** per-repository PHPStan cache instead of the machine-wide directory ([c0b1954](https://github.com/middag-io/middag-php-wordpress/commit/c0b195474bed5e8c88df2947863f65b9f0769516))

## [1.11.1](https://github.com/middag-io/middag-php-wordpress/compare/v1.11.0...v1.11.1) (2026-07-27)


### Refactoring

* apply the new Rector 2.5.8 rules ([#49](https://github.com/middag-io/middag-php-wordpress/issues/49)) ([1052eb7](https://github.com/middag-io/middag-php-wordpress/commit/1052eb7c6ff3c53c1e09724d46503eef591f681a))

## [1.11.0](https://github.com/middag-io/middag-php-wordpress/compare/v1.10.0...v1.11.0) (2026-07-25)


### Features

* **api:** promote the composition-root symbols consumers name to [@api](https://github.com/api) ([7e3385d](https://github.com/middag-io/middag-php-wordpress/commit/7e3385ddd6f79469f619f615da159ebf920827cc)), closes [#45](https://github.com/middag-io/middag-php-wordpress/issues/45)

## [1.10.0](https://github.com/middag-io/middag-php-wordpress/compare/v1.9.0...v1.10.0) (2026-07-24)


### Features

* **http:** AbstractWpController page base + Support coverage + first ADR ([53f810d](https://github.com/middag-io/middag-php-wordpress/commit/53f810da474292397bb6093edccd4757b8e11b39))
* **http:** add AbstractWpController page-controller base ([07e6c03](https://github.com/middag-io/middag-php-wordpress/commit/07e6c03955593a5629f11d29e4d4c9870731d0d2))


### Documentation

* **decisions:** bootstrap docs/decisions with WP-001 ([cbdbcb5](https://github.com/middag-io/middag-php-wordpress/commit/cbdbcb528a8c1e7c18f821ea4efda71b4463e16c))

## [1.9.0](https://github.com/middag-io/middag-php-wordpress/compare/v1.8.0...v1.9.0) (2026-07-24)


### Features

* **persistence:** add wpdb condition compiler for the query-engine port ([940f6f1](https://github.com/middag-io/middag-php-wordpress/commit/940f6f13ad8894adabeb0c8816b779c5f979aa23))
* **rest:** add attribute-driven REST routing kernel + registrar ([1048a48](https://github.com/middag-io/middag-php-wordpress/commit/1048a4854d6634a99941342d06e7b03f21ba288d))
* **rest:** run #[Middleware] chain in WpRestKernel; drop fail-closed guard ([2099604](https://github.com/middag-io/middag-php-wordpress/commit/209960419ad6a6d5e9ddce4fc8a35648d070f9a5))
* **support:** add CacheSupportPsr16, a PSR-16 adapter over the WP object cache ([6af7c14](https://github.com/middag-io/middag-php-wordpress/commit/6af7c14991ba90910a18f633ba58dfd431fd469e))


### Bug Fixes

* **support:** drop typed class constants for PHP 8.2 compatibility ([b8b1527](https://github.com/middag-io/middag-php-wordpress/commit/b8b15276875de092041dc2e05c059e6e104359d6))


### Refactoring

* **inertia:** delegate the Inertia v3 wire to the framework ([0348fd1](https://github.com/middag-io/middag-php-wordpress/commit/0348fd1ade41074d7db9ed9d57b4b47ff66d8997))

## [1.8.0](https://github.com/middag-io/middag-php-wordpress/compare/v1.7.0...v1.8.0) (2026-07-15)


### Features

* **cron:** async job port with Action Scheduler and WP-Cron drivers ([8feca3a](https://github.com/middag-io/middag-php-wordpress/commit/8feca3a4dd2503fa3ce9db9d4414ccff5e0754e7))
* **persistence:** options-backed schema version tracker ([5f2675c](https://github.com/middag-io/middag-php-wordpress/commit/5f2675c39a2860c72f1cf7e187efafec71c49413))

## [1.7.0](https://github.com/middag-io/middag-php-wordpress/compare/v1.6.1...v1.7.0) (2026-07-15)


### ⚠ BREAKING CHANGES

* **http:** remove legacy array-based Router
* **admin:** AdminRouteRegistrar now takes (HostComponentContextInterface, Http\Contract\RouterInterface, Framework HttpKernelInterface, ResponseEmitterInterface, callable fallback) — the array-based Router and the direct PSR-11 controller resolution are gone from the admin dispatch path. Kernel::routing() now returns the adapter Http\Contract\RouterInterface.

### Features

* **admin:** dispatch admin pages through the framework HTTP kernel ([a3e8ec1](https://github.com/middag-io/middag-php-wordpress/commit/a3e8ec1bb40272300761a33af180e8c3a215e43c))
* **bus:** WordPress host event bridge over native action hooks ([789baff](https://github.com/middag-io/middag-php-wordpress/commit/789baff013d370e76c737dc1b9c5293489da99d3))
* **http:** WpHttpKernel with WordPress #[Nonce] platform auth ([83cba16](https://github.com/middag-io/middag-php-wordpress/commit/83cba164c3ae624d93f2ada5d45e052bbd20ac2e))
* **routing:** Symfony-backed WpRouter with framework #[Route] attribute discovery ([82ea804](https://github.com/middag-io/middag-php-wordpress/commit/82ea804303219aa2aec631dc27263351833b910b))
* **runtime:** abstract WordPress kernel implementing the framework KernelInterface ([71fa365](https://github.com/middag-io/middag-php-wordpress/commit/71fa365dfd552ea30d8460da89f36d4a57b20922))
* **runtime:** WordPress kernel + host event bridge ([7c41068](https://github.com/middag-io/middag-php-wordpress/commit/7c410686eacf088388b215ac49fe8bce1753f946))


### Refactoring

* **http:** remove legacy array-based Router ([0233d3a](https://github.com/middag-io/middag-php-wordpress/commit/0233d3a564eb82098df05aa47728c84477a86bf1))


### Documentation

* **readme:** drop stale LogSupport priming obligation, document the kernel ([b60ce73](https://github.com/middag-io/middag-php-wordpress/commit/b60ce7364561af6ca19b3ef7ac2c07d5ceb5fda1))

## [1.6.1](https://github.com/middag-io/middag-php-wordpress/compare/v1.6.0...v1.6.1) (2026-07-14)


### Bug Fixes

* **autoload:** release the classmap host-stub exclusion ([8ba19e3](https://github.com/middag-io/middag-php-wordpress/commit/8ba19e3f652fed62262f4c39f9fec1300d4a8b91))

## [1.6.0](https://github.com/middag-io/middag-php-wordpress/compare/v1.5.0...v1.6.0) (2026-07-13)


### ⚠ BREAKING CHANGES

* **http:** Middag\WordPress\Http\Middleware\AuthMiddleware is removed and Middag\WordPress\Http\Controller\BaseController is renamed to AbstractWpRestController with a required RequestAuthenticatorInterface constructor argument. App-session JWT tokens are now issued and verified by consumer code; controllers receive an injected RequestAuthenticatorInterface (the library ships WpSessionAuthenticator for the WP-session case). No compatibility shim (hard-cutover).
* **routing:** 3 formal REST/ADMIN/PUBLIC surfaces per component (O5-LIB-02)
* **cron:** CronRegistrar API changed (hard-cutover, no shim):
    - `addEvent(string, CronInterval, callable)` -- 2nd arg no longer accepts a string.
    - ctor now requires `(HostComponentContextInterface, TranslatorInterface)`,
      resolved by the plugin's DI (mirrors the per-component pattern of LIB-03).
    - static `addIntervals()` + const `INTERVALS` removed; becomes the instance
      method `registerIntervals()`, with keys `{component}_{case->value}` in the
      `cron_schedules` filter -- two plugins in the same request no longer collide.
* **http:** CsrfGuard + SettingsPageRegistrar emit via ResponseEmitter (O5-LIB-04)
* **inertia:** injectable emitter + edge superglobal in InertiaAdapter (O5-LIB-04)
* **mail:** EmailTemplate renders via isolated $view, no extract() (O5-LIB-04)
* **logging:** LogSupport becomes stateless resolver + per-instance logger (O5-LIB-03)
* **inertia:** per-component InertiaAdapter + derived nonce (O5-LIB-03)

### Features

* **routing:** 3 formal REST/ADMIN/PUBLIC surfaces per component (O5-LIB-02) ([7af6cc6](https://github.com/middag-io/middag-php-wordpress/commit/7af6cc6de5d7c39cc10639d65d2ab42d52b78014))
* **security:** typed catalog of WP + WooCommerce capabilities ([85794ef](https://github.com/middag-io/middag-php-wordpress/commit/85794ef2c3b94dc2f7db18ca563b4aa487777c63))


### Refactoring

* **cron:** type-safe CronInterval enum + i18n + per-component prefix (O5-LIB-06) ([e9283cf](https://github.com/middag-io/middag-php-wordpress/commit/e9283cf1473e5001a5f62e17aeb8149c0f5f8dd2))
* **http:** CsrfGuard + SettingsPageRegistrar emit via ResponseEmitter (O5-LIB-04) ([24de2e9](https://github.com/middag-io/middag-php-wordpress/commit/24de2e9877073bd93475c7719a0641fefbb0ee79))
* **http:** remove static AuthMiddleware; inject request auth into the controller (O5-LIB-05, O5-LIB-01) ([7281777](https://github.com/middag-io/middag-php-wordpress/commit/72817779779e480aab779dad6cc19ed5ce90430e))
* **inertia:** injectable emitter + edge superglobal in InertiaAdapter (O5-LIB-04) ([96ebf37](https://github.com/middag-io/middag-php-wordpress/commit/96ebf37bb47ca987f64cc534e0d684f8dd599ccb))
* **inertia:** per-component InertiaAdapter + derived nonce (O5-LIB-03) ([34514fd](https://github.com/middag-io/middag-php-wordpress/commit/34514fd49ae235e569ddd40a86056f65f8f11501))
* **logging:** LogSupport becomes stateless resolver + per-instance logger (O5-LIB-03) ([db7841a](https://github.com/middag-io/middag-php-wordpress/commit/db7841a0788ada46454cb56e62947daaa7c99b35))
* **mail:** EmailTemplate renders via isolated $view, no extract() (O5-LIB-04) ([12b4553](https://github.com/middag-io/middag-php-wordpress/commit/12b4553846f320e6d6891d6e75f125e86d18904a))


### Miscellaneous

* release middag-io/wordpress as 1.6.0 ([31c86d6](https://github.com/middag-io/middag-php-wordpress/commit/31c86d69e5b3ec0bbebc28b9711ec8452d948b46))

## [1.5.0](https://github.com/middag-io/middag-php-wordpress/compare/v1.4.0...v1.5.0) (2026-07-09)


### ⚠ BREAKING CHANGES

* **logging:** Middag\WordPress\Logging\PhpErrorLogLogger is removed. Use Middag\Framework\Logging\ErrorLogFallbackLogger instead (identical behaviour and constructor signature).

### Bug Fixes

* **tests:** make AuthMiddlewareTest and WpMaintenanceGateTest host-independent ([0d9fa07](https://github.com/middag-io/middag-php-wordpress/commit/0d9fa07b2d5a8c6560a44845efc910981c64ac3b))


### Refactoring

* **logging:** relocate error_log fallback to framework ([1a4c901](https://github.com/middag-io/middag-php-wordpress/commit/1a4c901ffb5fb8cc8d7691aa6a62a8b5161ab332))


### Miscellaneous

* **deps:** require middag-io/framework ^1.7 ([d577ef5](https://github.com/middag-io/middag-php-wordpress/commit/d577ef55b1bcbf5f05a668f931fe4dcc48267fe5))

## [1.4.0](https://github.com/middag-io/middag-php-wordpress/compare/v1.3.0...v1.4.0) (2026-07-09)


### ⚠ BREAKING CHANGES

* **runtime:** Middag\WordPress\Kernel\* FQCNs are gone; import Middag\WordPress\Runtime\* instead. Framework contracts (Middag\Framework\Kernel\*) are unaffected.

### Refactoring

* **runtime:** move Kernel namespace to Runtime ([3b3c5d8](https://github.com/middag-io/middag-php-wordpress/commit/3b3c5d81b47713f801e539b5ade4d2634e7ee9d7))


### Miscellaneous

* release 1.4.0 ([ebbf114](https://github.com/middag-io/middag-php-wordpress/commit/ebbf1148f4934e3d89b9056eac53f0a06ad146c6))

## [1.3.0](https://github.com/middag-io/middag-php-wordpress/compare/v1.2.0...v1.3.0) (2026-07-09)


### ⚠ BREAKING CHANGES

* requires middag-io/framework with PascalCase enum cases.
* **inertia:** Http\Inertia\PageContractNormalizer is removed and InertiaAdapter no longer normalizes the `contract` prop. Callers must pass the canonical PageContract shape directly.
* **logging:** the @api class Middag\WordPress\Logging\ErrorLogLogger is renamed to Middag\WordPress\Logging\PhpErrorLogLogger with no BC alias. Consumers instantiating the old class must update the reference.

### Features

* adopt PascalCase enum cases from middag-io/framework + guard test ([f02321e](https://github.com/middag-io/middag-php-wordpress/commit/f02321ed59ed94803121bc95e7a27fa7d4ca824b))


### Refactoring

* **inertia:** drop PageContractNormalizer, accept only canonical contract ([c7cc37c](https://github.com/middag-io/middag-php-wordpress/commit/c7cc37c8009d4c42719aca6cfee8fa201c482881))
* **logging:** rename ErrorLogLogger to PhpErrorLogLogger ([1ae6803](https://github.com/middag-io/middag-php-wordpress/commit/1ae6803d4b41430430f405808d9bc0e5636e23f4))
* **settings:** move FieldType into Settings\Enum namespace ([6d7e225](https://github.com/middag-io/middag-php-wordpress/commit/6d7e2250d2650f6821ceec33c91de6a1c932d3cd))


### Documentation

* **logging:** position channel factory as canonical path, add channel test ([49e630b](https://github.com/middag-io/middag-php-wordpress/commit/49e630b508f1a1636f9652842f7b133142311e41))
* retire blocked-work backlog ([d33332d](https://github.com/middag-io/middag-php-wordpress/commit/d33332d656acb82231446d56c7504e76df09547d))


### Miscellaneous

* **deps:** drop v prefix from framework constraint ([c5f23e4](https://github.com/middag-io/middag-php-wordpress/commit/c5f23e4cc87fc1f5cebef35ea6910f94f36dff97))
* **deps:** raise framework floor to ^1.5 ([ab93759](https://github.com/middag-io/middag-php-wordpress/commit/ab937598d6581e529e7df801d2ebefb89e4541fb))
* **deps:** raise framework floor to ^1.6 ([481ef1e](https://github.com/middag-io/middag-php-wordpress/commit/481ef1e7928821ace6c199904fb767719eddd740))
* release 1.3.0 ([4e0e021](https://github.com/middag-io/middag-php-wordpress/commit/4e0e0216003444beb95e23ad8c3b22f6b347f1de))
* release wordpress 1.3.0 ([419f1e8](https://github.com/middag-io/middag-php-wordpress/commit/419f1e81cb5542bf5d42aef9ef0157ce3852cff2))

## [1.2.0](https://github.com/middag-io/middag-php-wordpress/compare/v1.1.4...v1.2.0) (2026-07-08)


### ⚠ BREAKING CHANGES

* normalize WordPress adapter structure

### Refactoring

* normalize WordPress adapter structure ([04b9ce0](https://github.com/middag-io/middag-php-wordpress/commit/04b9ce071614d2b428c83196e7dbd5af0ac4e89e))


### Documentation

* note the future WP-Cron async binding boundary ([1a7988c](https://github.com/middag-io/middag-php-wordpress/commit/1a7988cb8715134f27b376977297bae6291a6ad2))


### Miscellaneous

* release wordpress 1.2.0 ([0bed1db](https://github.com/middag-io/middag-php-wordpress/commit/0bed1db797e4c739efd354004c2bfb2d517709b5))

## [1.1.4](https://github.com/middag-io/middag-php-wordpress/compare/v1.1.3...v1.1.4) (2026-07-07)


### Miscellaneous

* **deps:** bump middag-io/framework to ^1.2.0 ([ceff642](https://github.com/middag-io/middag-php-wordpress/commit/ceff64288fbd2d97da0de4999f62a25503923b2d))
* release 1.1.4 ([192a324](https://github.com/middag-io/middag-php-wordpress/commit/192a324ea453755cd226ab92b12033ce18033ef0))
* release 1.1.4 ([befa55c](https://github.com/middag-io/middag-php-wordpress/commit/befa55c362dac9c5ec91854edcbe66476669eb51))

## [1.1.3](https://github.com/middag-io/middag-php-wordpress/compare/v1.1.2...v1.1.3) (2026-07-06)


### Bug Fixes

* **settings:** reject invalid HTML attribute names in FieldRenderer ([2f32755](https://github.com/middag-io/middag-php-wordpress/commit/2f32755984c6a07addfd2a575a076b487995f7e5))
* **settings:** sanitize RawHtml field values by default ([3d675b7](https://github.com/middag-io/middag-php-wordpress/commit/3d675b78ec56cadd7074caa118bb60570e48540f))


### Refactoring

* **persistence:** narrow QueryBuilder::find guard to instanceof WP_Post ([b257b23](https://github.com/middag-io/middag-php-wordpress/commit/b257b2341b432eefdb09adbc8b98a8744c2d9117))


### Documentation

* close the quality gates and move the coverage tail to the backlog ([71f6982](https://github.com/middag-io/middag-php-wordpress/commit/71f698221cb760556b3de5ffbc475dab428e2750))

## [1.1.2](https://github.com/middag-io/middag-php-wordpress/compare/v1.1.1...v1.1.2) (2026-07-05)


### Documentation

* **api:** add API-STABILITY.md and link it from CONTRIBUTING ([48eeb56](https://github.com/middag-io/middag-php-wordpress/commit/48eeb5662b5713fa70ea0fe722ec3264f1da4300))
* **api:** tag remaining src types @api/[@internal](https://github.com/internal) ([e91f0c8](https://github.com/middag-io/middag-php-wordpress/commit/e91f0c8ec552b4f0c59aa096901586ea790dd337))


### Miscellaneous

* **composer:** add keywords, homepage and support metadata ([7017dbe](https://github.com/middag-io/middag-php-wordpress/commit/7017dbeb4302aed8c22c18815b49b26206282df5))
* **hooks:** accept the breaking-change marker in commit-msg ([ab301da](https://github.com/middag-io/middag-php-wordpress/commit/ab301da1b7da7af6e1aa4751e889ba6889ed3822))
* release 1.1.2 ([f1b359d](https://github.com/middag-io/middag-php-wordpress/commit/f1b359dfad0a2c46fed6c23c44d3730eee32ceb6))

## [1.1.1](https://github.com/middag-io/middag-php-wordpress/compare/v1.1.0...v1.1.1) (2026-07-03)


### ⚠ BREAKING CHANGES

* **lifecycle:** the @api class Middag\WordPress\Lifecycle\Container was removed; consumers must boot through the framework ContainerFactory / BootstrapInterface instead.
* **kernel:** Middag\WordPress\Kernel\WordPressBootstrap is now Middag\WordPress\Kernel\WpBootstrap and Middag\WordPress\Kernel\Loader\WordPressHookfileLoader is now Middag\WordPress\Kernel\Loader\WpHookfileLoader.

### Bug Fixes

* **hook:** require an explicit hook directory and derive fqcn from it alone ([93076d5](https://github.com/middag-io/middag-php-wordpress/commit/93076d5755f82a41284949c2ec2eb1723f211774))
* **http:** detach mtls curl action after each request and fail loudly when unapplied ([a89db85](https://github.com/middag-io/middag-php-wordpress/commit/a89db85de1b5992244ba53a5216760a45dad7774))


### Refactoring

* **kernel:** unify host prefix on wp bootstrap classes ([c3c2031](https://github.com/middag-io/middag-php-wordpress/commit/c3c203178bb3645c4971175eedceb732a05b6863))
* **lifecycle:** remove dead static container facade ([609785f](https://github.com/middag-io/middag-php-wordpress/commit/609785f972bfb439ae9eda1505e1c97b4cd42fd2))


### Documentation

* align adapter docs with lote b (bridge, boundary guard, scripts) ([b8d00aa](https://github.com/middag-io/middag-php-wordpress/commit/b8d00aabbdcabd28a30df3e64cc63dd4acc30ed3))
* **contributing:** record the audit-consolidation patch exception ([285479c](https://github.com/middag-io/middag-php-wordpress/commit/285479ce806d95461099fb9ca52de98332c26bcc))
* **versioning:** adopt the family 1.x policy and drop inert pre-major flags ([cfaa359](https://github.com/middag-io/middag-php-wordpress/commit/cfaa3596902469adbd614fb4e7396bcb796ecf42))


### Miscellaneous

* **composer:** align scripts with the canonical baseline ([c652ca3](https://github.com/middag-io/middag-php-wordpress/commit/c652ca393157614579607fddb7d9f0d63c1e812e))
* **dev:** add php 8.2 parse-level lint script ([5e8318d](https://github.com/middag-io/middag-php-wordpress/commit/5e8318daf642270d54a97ec1decc06ffcbc13752))
* release 1.1.1 ([6ac8b4e](https://github.com/middag-io/middag-php-wordpress/commit/6ac8b4e29bcaf01e9e335717f077b005a77f05ea))

## [1.1.0](https://github.com/middag-io/middag-php-wordpress/compare/v1.0.1...v1.1.0) (2026-07-03)


### ⚠ BREAKING CHANGES

* **structure:** class namespaces moved — Infrastructure\Bus, Persistence, User, Email, Frontend and Middleware no longer exist; consumers must update imports.

### Features

* **definition:** add declarative post type, taxonomy, cron schedule and shortcode definitions ([9b1fca9](https://github.com/middag-io/middag-php-wordpress/commit/9b1fca9462e6c900ff3cc5e3de2fdaa98b116917))
* **filesystem:** add WpUploadsFilesystem wiring the framework Filesystem port over uploads dir ([bbf038f](https://github.com/middag-io/middag-php-wordpress/commit/bbf038fa5c285ba26884d3e6a754b88976b04835))
* **http:** add HttpClient/HttpResponse over WP_Http with one-shot mTLS via http_api_curl ([fb2b3b9](https://github.com/middag-io/middag-php-wordpress/commit/fb2b3b9ef3fc352230009f6217bb496cebbb3b40))
* **logging:** add PSR-3 ErrorLogLogger over error_log ([9ec3cdb](https://github.com/middag-io/middag-php-wordpress/commit/9ec3cdb936838bf4e3832cc4b782b5fb27cba1b7))
* **mail:** add WpMailer wiring the framework Mail port over wp_mail ([15cbf35](https://github.com/middag-io/middag-php-wordpress/commit/15cbf35abe3b04e7b1a8b2e1696c4c8e95037902))
* **security:** add CapabilityRegistrar for role capability registration ([401d169](https://github.com/middag-io/middag-php-wordpress/commit/401d1698d06c53efb18d7bf561020df31afc26a4))
* **settings:** add declarative Settings API (Tab/Section/Field, escaped renderer, registrar) ([34a06b2](https://github.com/middag-io/middag-php-wordpress/commit/34a06b25d676122f1f04962d7438216a60c166a4))
* **support:** add Support seams (admin, cache, meta, post type, shortcode, transient, upload) ([3ec25e7](https://github.com/middag-io/middag-php-wordpress/commit/3ec25e7662bbddb37b7f4b5b0ec9345e3a666d4b))


### Refactoring

* **structure:** reorganize namespaces to host adapter layout ([266c954](https://github.com/middag-io/middag-php-wordpress/commit/266c95422ddfb55e5481fb05f1a4a6b38470c7f7))


### Miscellaneous

* **deps:** require middag-io/framework ^1.0.2 and firebase/php-jwt ^7.0 ([1186a53](https://github.com/middag-io/middag-php-wordpress/commit/1186a530defb527c05c1a7749997413709cefe15))

## [1.0.1](https://github.com/middag-io/middag-php-wordpress/compare/v1.0.0...v1.0.1) (2026-06-30)


### Documentation

* align CONTRIBUTING + CI dependency guidance with Packagist publication ([66dc7aa](https://github.com/middag-io/middag-php-wordpress/commit/66dc7aae36c326c9388c64c28cf9ba585f18544d))

## [1.0.0](https://github.com/middag-io/middag-php-wordpress/compare/v0.3.1...v1.0.0) (2026-06-27)


### Bug Fixes

* **deps:** require middag-io/framework ^1.0 ([b334d4c](https://github.com/middag-io/middag-php-wordpress/commit/b334d4cde431b237d81dec316305c9c3fdd34526))


### Miscellaneous Chores

* release 1.0.0 ([bfb8a98](https://github.com/middag-io/middag-php-wordpress/commit/bfb8a989f45609978a65d95481434ad8fe78fa1a))

## [0.3.1](https://github.com/middag-io/middag-php-wordpress/compare/v0.3.0...v0.3.1) (2026-06-26)


### Bug Fixes

* **i18n:** replace PT-BR strings with English and neutral config prefixes ([3debcba](https://github.com/middag-io/middag-php-wordpress/commit/3debcba7d07f46d01212e135012b0c05dc185a10))

## [0.3.0](https://github.com/middag-io/middag-php-wordpress/compare/v0.2.1...v0.3.0) (2026-06-26)


### Miscellaneous Chores

* initial public release ([18b17de](https://github.com/middag-io/middag-php-wordpress/commit/18b17dec40ddd30b4fc2d37a0123324eecff7d3c))

## [0.2.1](https://github.com/middag-io/middag-php-wordpress/compare/v0.2.0...v0.2.1) (2026-06-06)


### Miscellaneous Chores

* release 0.2.1 ([efb110a](https://github.com/middag-io/middag-php-wordpress/commit/efb110a8ea9e0691e561644735bfcb52aeeb13bc))

## [0.2.0](https://github.com/middag-io/middag-php-wordpress/compare/v1.0.1...v0.2.0) (2026-05-25)


### ⚠ BREAKING CHANGES

* RouteRegistrar now requires ContainerInterface in constructor. HookRegistrar constructor params are optional (backward compatible). CronHandler::dispatch() signature changed.

### Features

* **dto:** add PaymentEvent + CrmProviderInterface from framework (B-144, PD-043 A) ([c6e551e](https://github.com/middag-io/middag-php-wordpress/commit/c6e551ee96772e9d8870b1ebec61efa743b6aaa6))
* extract 23 WP adapter files from the upstream MIDDAG codebase ([c430244](https://github.com/middag-io/middag-php-wordpress/commit/c43024468dedbe841a25a2b1bb1feef79924b5ec))
* extract plugin components and implement framework adapter contracts ([6c46056](https://github.com/middag-io/middag-php-wordpress/commit/6c4605635568daf7fd22babdef6a4f55f369f422))
* **kernel:** A2.0.7 WordPressBootstrap — stub getProjectRoot/getOptions (D-024) ([7e40beb](https://github.com/middag-io/middag-php-wordpress/commit/7e40bebdb5ffe5a5b6312e5468b4c0553aac70e4))
* **transport:** add WpCronTransport for JobBus (B-152) ([fce1f60](https://github.com/middag-io/middag-php-wordpress/commit/fce1f60db0f9bd5b0f602e9dd343887e5557da2a))
* **wordpress:** WordPressHookfileLoader with 3 discovery sources ([f22cef6](https://github.com/middag-io/middag-php-wordpress/commit/f22cef684df670e7e58772b18ef8fdf5db091c14))


### Bug Fixes

* **imports:** A3.7.2 update Bus contracts to Contract\Bus\* (framework D-045) ([6c564d7](https://github.com/middag-io/middag-php-wordpress/commit/6c564d7ff879509aabcf34d7dfe183dc27fd14e7))
* **imports:** A3.7.6 update Core cross-cutting contracts to Contract\Core\* (framework D-045) ([e36bdaa](https://github.com/middag-io/middag-php-wordpress/commit/e36bdaa2db1b194ca4e36655abf035648d393673))
* pass --config=.php-rector.php so rector picks up the project config ([5b4a67a](https://github.com/middag-io/middag-php-wordpress/commit/5b4a67a52f093f014dda450bdf40a592e13999ef))
* replace a product-specific env helper with framework-native resolveEnv ([b6a8767](https://github.com/middag-io/middag-php-wordpress/commit/b6a87675eb01df67363182eecda0bd47128156b8))
* **test:** add framework interface stubs for standalone testing ([0c11d63](https://github.com/middag-io/middag-php-wordpress/commit/0c11d63d9059c79c366ca8afe4da72e949e0e83e))
* use semver constraints for internal deps ([5900544](https://github.com/middag-io/middag-php-wordpress/commit/5900544ce5e054960c46d4f312e6e3d4587c7111))
* **wordpress:** BL-P0-WP-FRONTEND-MISSING — restore HookfileLoader + Frontend subsystem ([4508a74](https://github.com/middag-io/middag-php-wordpress/commit/4508a7402f2d2f18734e044590dca4dd8126eb38))


### Miscellaneous Chores

* **release:** force next cut at v0.2.0 (BREAKING→MINOR pre-major) ([863ff9b](https://github.com/middag-io/middag-php-wordpress/commit/863ff9b7f7f0eeec1e48bd09546a53f76a7a44f8))
* **release:** re-force v0.2.0 cut ([db14c8d](https://github.com/middag-io/middag-php-wordpress/commit/db14c8d5588ca4c62a2f7c198dbf560143ce0b96))


### Code Refactoring

* replace static Container calls with constructor injection ([42414fd](https://github.com/middag-io/middag-php-wordpress/commit/42414fd42c012a6259efcc2f29fe69ed144bbaa9))

## [1.0.1](https://github.com/middag-io/middag-php-wordpress/compare/v1.0.0...v1.0.1) (2026-05-14)


### Bug Fixes

* replace a product-specific env helper with framework-native resolveEnv (b6a8767)

## 1.0.0 (2026-05-14)


### ⚠ BREAKING CHANGES

* RouteRegistrar now requires ContainerInterface in constructor. HookRegistrar constructor params are optional (backward compatible). CronHandler::dispatch() signature changed.

### Code Refactoring

* replace static Container calls with constructor injection (42414fd)

## 0.1.1 (2026-05-13)


### Bug Fixes

* use semver constraints for internal deps (5900544)
