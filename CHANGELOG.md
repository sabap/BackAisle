# Changelog

## [0.5.143] - 2026-12-10

- A switch can be marked Exclude from topology. It stays in inventory and on the rack. It stays off the topology map, and the collector does not read its neighbors.
- A stored CDP link that names that switch is left off the map, so the name does not return as a switch that is not in inventory.
- Signed-in pages use app.css?v=layout23. The topology page uses topology.css?v=topo4. Login stays layout6.
- collector.py changed. The collector reloads when collector.py is newer than the running process. The writer does not need a restart.

## [0.5.142] - 2026-12-10

- The neighbor read also stores the switch serial, the firmware, and the counters on each CDP link. A serial already stored is left as it is. Firmware is replaced when the switch reports one. A model is filled only when that field is empty.
- A stack member receives the chassis that matches its member number. Switch 1 is written on the managed switch when no member is numbered 1. The other chassis rows are listed on the managed switch.
- When CDP leaves the local port name blank, the interface name from the switch is used. The link list and the device page show speed and a rate after two reads. The moving glow is not a traffic reading.
- Signed-in pages use app.css?v=layout23. The topology page uses topology.css?v=topo4. Login stays layout6.
- collector.py changed. The collector reloads when collector.py is newer than the running process. The writer does not need a restart.

## [0.5.141] - 2026-12-09

- The switch section of device properties no longer has a Network module list. Add a network module from the chassis section on that page, or from the template kit.
- Saving the rest of the device form does not add or remove an installed module.
- Signed-in pages use app.css?v=layout23. The topology page uses topology.css?v=topo4. Login stays layout6.
- collector.py did not change. The collector does not need a restart. The writer does not need a restart.

## [0.5.140] - 2026-12-09

- Inventory, Add device, has Stack member for a switch. Choose the master and a member number from 1 to 8. Site, building, IDF closet, and rack label come from that master. The closet group is copied with them.
- IP, hostname, SNMPv3 credentials, the web login, and sensor expected stay hidden. Those stay on the master. A template can still set the model and the height. Credentials on that template are not copied onto the member.
- Leave Stack member off to add a switch the usual way. The device page still has Part of a stack, with Master or Member.
- A member with no hostname shows as Member and its number on the inventory list and on the device page. Place it on the rack afterward. The green line draws when two or more switches from that stack sit on the same face.
- Signed-in pages use app.css?v=layout23. The topology page uses topology.css?v=topo4. Login stays layout6.
- collector.py did not change. The collector does not need a restart. The writer does not need a restart.

## [0.5.139] - 2026-12-09

- Each physical switch is its own inventory device. Check Part of a stack, then choose Master or Member. A member picks the master switch and a member number from 1 to 8. Leave the address empty when the master is the switch you manage.
- The rack picture draws a bright green line through the switches in that stack when two or more sit on the same face. A patch panel can sit between them. The line shows on the closet rack strip, the rack front and rear, and the closet fronts on the NOC wall. One switch on a face draws no line.
- The extra member rows that used to sit on one device are removed when the site opens. Add each of those switches as its own device. A switch that is already checked stays checked. The next save chooses Master or Member.
- Network module on a switch paints that module onto the rack picture. The switch template needs a network module bay, and the module needs a picture. Leave the list empty when the switch has no network module.
- The topology map shows the master. A stack member stays in inventory and stays off the map. GigabitEthernet2/0/20 on the master is member 2.
- The map stays on Topology. The public status page is unchanged.
- Signed-in pages use app.css?v=layout23. The topology page uses topology.css?v=topo4. Login stays layout6.
- collector.py did not change, so this release does not recycle the collector. The member skip is picked up the next time the collector process starts. The writer does not need a restart.

## [0.5.138] - 2026-12-07

- Edge switches sit on a wide ring that uses the height of the topology map. The Radius control above the map sets how far those dots sit from the middle. The cores stay in the middle. The last Radius choice stays in this browser.
- The map still fits the page. It does not add a horizontal scroll bar.
- The map stays on Topology. The public status page is unchanged.
- Signed-in pages use app.css?v=layout23. The topology page uses topology.css?v=topo4. Login stays layout6.
- The collector does not need a restart. The writer does not need a restart.

## [0.5.137] - 2026-12-07

- Core switches sit in the middle of the topology map. Every other switch is a dot. A VRRP pair sits together in the middle. Mark both as core switches to keep the pair in the middle. A neighbor that is not in inventory is a hollow dot. Hover a dot for the name.
- The map fits the page. It does not add a horizontal scroll bar. The links list and the switch table stay below the map.
- A glow moves along each CDP line, the dots drift a little, and the core rings pulse. The moving glow is not a traffic reading. A browser that asks for less motion leaves the animation off.
- The map stays on Topology. The public status page is unchanged.
- Signed-in pages use app.css?v=layout23. The topology page uses topology.css?v=topo3. Login stays layout6.
- The collector does not need a restart. The writer does not need a restart.

## [0.5.136] - 2026-12-07

- The topology map keeps its height. A map with core and edge rows is 320 pixels tall, and each switch stays a full box. When the map is wider than the page, scroll sideways to see the rest.
- Signed-in pages use app.css?v=layout23. The topology page uses topology.css?v=topo2. Login stays layout6.
- The collector does not need a restart. The writer does not need a restart.

## [0.5.135] - 2026-12-07

- The stack connector on the rack picture is bright green. A dark green edge sits under it so the line still shows on a light photo and across a patch panel.
- The name in the Devices card on a rack opens that device. This includes a switch, a patch panel, and any other unit on the rack.
- Signed-in pages use app.css?v=layout23. The topology page also uses topology.css?v=topo1. Login stays layout6.
- The collector does not need a restart. The writer does not need a restart.

## [0.5.134] - 2026-12-07

- A switch can be marked as a VRRP pair. Checked switches sit together at the left of their row on the topology map. Mark both as core switches to keep the pair on the top row.
- A switch can be marked as a stack. SNMP and management stay on that one switch. GigabitEthernet1/0/20 is member 1, and GigabitEthernet2/0/20 is member 2. Leave this off for a chassis or a switch that is not stacked.
- Each stack member keeps its own height and its own U. A patch panel can sit between members. Bottom U and Height are the member named on this switch. The other members are separate rows on the same rack. A blank Bottom U skips a row. Turning Switch stack off removes those rows.
- When more than one member is placed, the rack picture draws a line through those U positions. The line is drawn on top of the pictures. It shows on the closet rack strip, the rack front and rear, and the closet fronts on the NOC wall. One placed member does not draw a line.
- Another unit cannot be placed on a stack member, and a drag onto that U is refused.
- The member rows are created when the site opens after the update.
- Signed-in pages use app.css?v=layout23. The topology page also uses topology.css?v=topo1. Login stays layout6.
- The collector does not need a restart. The writer does not need a restart.

## [0.5.133] - 2026-12-07

- Topology sits next to Inventory. Core switches are on the top row. Every other switch is an edge until you mark it as a core on the device. A neighbor that is not in inventory is a dashed box. Neighbors that are not switches stay off the map.
- The switch form has Core switch. Leave it off for an edge switch.
- Lines come from Cisco CDP. The collector reads neighbors about every 30 minutes, and that read stays off the UPS poll. Read neighbors asks for a pass on the next collector check. The page does not send SNMP. A failed read keeps the last good links. A scheduled read runs only for an enabled switch that has an address and an SNMPv3 profile.
- Until a read succeeds, the page lists the switches in inventory and says no neighbors have been read. The neighbor tables are created when the site opens after the update, and again when the collector reloads.
- The map asks you to sign in. The public status page is unchanged.
- Signed-in pages use app.css?v=layout23. The topology page also uses topology.css?v=topo1. Login stays layout6.
- The collector reloads when collector.py is newer than the running process. The writer does not need a restart.

## [0.5.132] - 2026-12-02

- Admin, NOC wall shows a preview of the wall beside the controls. The turn switch, the speed, the viewing angle, and the zoom update that preview before you save. Save NOC wall keeps the view. The display uses the saved values on its next refresh.
- The zoom slider scales the wheel. The default zoom keeps the focused closet at its current size. A lower zoom pulls back so more of the ring shows. A higher zoom brings the focused closet closer.
- Signed-in pages use app.css?v=layout23. Login stays layout6.
- The collector does not need a restart. The writer does not need a restart.

## [0.5.131] - 2026-12-01

- The NOC wall lists the ten most recent alerts on the left, just above the graphs. The list overlaps the near side of the wheel and stays clear of the focused closet. The cards are translucent, so the wheel still shows through them.
- An open alert keeps its severity color. An acknowledged alert stays that color and reads Acked. A cleared alert turns green and shows a check. A cleared alert remains on the list for two minutes, then leaves.
- Signed-in pages use app.css?v=layout23. Login stays layout6.
- The collector does not need a restart. The writer does not need a restart.

## [0.5.130] - 2026-12-01

- The focused closet on the NOC wheel stays the same size. The other closets sit farther out on a wider wheel, including the ones behind it. The whole ring stays on the screen.
- Signed-in pages use app.css?v=layout23. Login stays layout6.
- The collector does not need a restart. The writer does not need a restart.

## [0.5.129] - 2026-12-01

- The NOC carousel keeps the facing closet on screen. A long list of closets no longer sits past the edge of the display.
- Every closet that has equipment is on the wheel. A closet with racks shows those rack fronts. A closet without a rack drawing says so. The number above the closet is still the newest temperature sample.
- Signed-in pages use app.css?v=layout23. Login stays layout6.
- The collector does not need a restart. The writer does not need a restart.

## [0.5.128] - 2026-12-01

- The NOC wall is a public carousel of IDFs. Each closet is the front of its racks. The number above a closet is the newest temperature sample in that closet. A warning lights the closet yellow. A critical alarm lights it red, and red wins when both are open. An informational alert does not light the closet.
- The graphs at the bottom match the Dashboard charts for power, temperature, and humidity.
- The wall does not ask for a login. Open /noc.php on a display, including a UniFi Connect Display Pro. Admin, NOC wall sets the turn speed, the viewing angle, the zoom, and an optional token. An empty token leaves the wall open to anyone who can reach the address. The display applies those settings.
- Signed-in pages use app.css?v=layout23. Login stays layout6.
- The collector does not need a restart. The writer does not need a restart.

## [0.5.127] - 2026-12-01

- When Connection cannot verify the TLS certificate, Organization, Vendor integrations asks an administrator to download the public CA certificate list and install it for this site. Run Test again after it finishes. Anyone else sees that an administrator installs the list.
- Connection calls use that installed list.
- Signed-in pages use app.css?v=layout23. Login stays layout6.
- The collector does not need a restart. The writer does not need a restart.

## [0.5.126] - 2026-12-01

- Organization has Vendor integrations. Add vendor stores a Connection (MarkITplace) account. Choose production or the QA site. Enter the service account email and password. Client ID and client secret are optional. Assets criteria and Expirations criteria are optional and come from a saved report.
- The password is stored outside the database and is not shown again. Test checks that Connection accepts the account. Sync matches serial numbers already in BackAisle and fills the invoice number, the PO number, and the warranty expiration. Sync does not add devices. A stored warranty date stays when Connection sends none. Sync does not run on a timer.
- A device page shows Invoice number, PO number, Warranty expiration, and Purchased from when those values are present.
- Power, Vendors stays the CyberPower onboarding page.
- Signed-in pages use app.css?v=layout23. Login stays layout6.
- The collector does not need a restart. The writer does not need a restart.

## [0.5.125] - 2026-11-30

- Dashboard, IDFs, UPS Fleet, Batteries, and Climate ask SQL Server for the newest sample with a direct read. The temperature value is the newest row that has a temperature. SQLite keeps the lookup it already used.
- Two indexes on the sample history support those reads. One is device and time. The other is the same key for rows that have a temperature. A missing index is built in a separate process, so a page timeout does not undo the build. The first open after this update can still wait while SQL Server builds the indexes. A timing line with route /sample-index is that build.
- Signed-in pages use app.css?v=layout23. Login stays layout6.
- The collector does not need a restart. The writer does not need a restart.

## [0.5.124] - 2026-11-30

- A page that takes longer than half a second writes a timing line. The line names the page and the steps that ran. It leaves out device names, addresses, and row data. A faster page writes nothing.
- Admin has Detailed timing. While it is on, every signed-in page writes a timing line. Turn it off after the slow page has been opened once.
- Admin can download a support bundle. The bundle has the version, the database type, row counts, index names, the timing log, and a shortened error log. Addresses and passwords are removed.
- Signed-in pages use app.css?v=layout23. Login stays layout6.
- The collector does not need a restart. The writer does not need a restart.

## [0.5.123] - 2026-11-30

- Signed-in pages skip the search for pending update files unless an update has staged files. The search still runs while those files are waiting.
- System CPU and memory alerts reuse one reading for five minutes. The Admin Server page still reads processor and memory when the page opens.
- Database setup runs again when the schema files change, and again after a database restore.
- The dashboard builds each closet name from the location list already loaded.
- Signed-in pages use app.css?v=layout23. Login stays layout6.
- The collector does not need a restart. The writer does not need a restart.

## [0.5.122] - 2026-11-30

- On a rack page, an infrastructure editor can drag a placed unit to another U. A click still opens that unit. The closet row stays a sideways pan.
- An empty span saves immediately. Height and face stay the same, and the unit stays on that rack. Dropping it on its current U saves nothing.
- One unit in the way is a trade only when that unit fits in the space being vacated, the two new spans do not still overlap, and a third unit is not in that space. The page asks before anything moves.
- Any other occupied drop writes nothing and names the units in the way. A front-only unit can share a U with a rear-only unit. A UPS fills the rack depth.
- The server checks the span again while saving. A span taken in the meantime is refused. Device properties still has Bottom U.
- Signed-in pages use app.css?v=layout23. Login stays layout6.
- The collector does not need a restart. The writer does not need a restart.

## [0.5.121] - 2026-11-25

- Inventory has one Add device button. Choose UPS, Switch, Router, Patch panel, or Other. A UPS asks for the vendor first, then a template for that vendor. Factory defaulted is available for CyberPower when the person can edit the organization. On, it asks for a config profile and the Web/SSH/FTP login to write on the card, signs in with the factory account, and queues the same provision job as Add default UPS. Minimum firmware and the battery date still come from Power, Vendors. Off, the Web/SSH/FTP login is the login used to connect.
- A config profile can be named when it is created. One UPS uses that name. Several UPS units each use the hostname. The device page requires a name. Organization, Config profiles can rename a profile. The saved file stays where it is. A name already in use is refused.
- UPS fleet shows the RMCARD firmware from SNMP. The device page labels UPS firmware and RMCARD separately. The collector stores the card version on the climate poll. A dash means that reading is not stored yet. A missed read leaves a stored version in place.
- Signed-in pages use app.css?v=layout22. Login stays layout6.
- The collector reloads when collector.py is newer than the running process. The writer does not need a restart.

## [0.5.120] - 2026-11-25

- A UPS can stand on the closet floor. The closet page lists those units. Placement on a device is In a network rack, On the closet floor, or Not placed.
- A template Primary form is Rackmount or Pedestal. Existing templates start as Rackmount. A rackmount UPS on the floor turns its front and rear pictures 90 degrees. A pedestal UPS stays upright.
- Signed-in pages use app.css?v=layout20. Login stays layout6.
- The collector does not need a restart. The writer does not need a restart.

## [0.5.119] - 2026-11-25

- After FTP answers, SNMP is polled for up to 90 seconds. The step says SNMP is not answering yet while it waits. A poll that is still waiting does not write the profile again.
- An update keeps the 5 newest site packages and the 5 newest application-file backups. Older files in those two groups are removed. Admin, Updates sets that count from 1 to 50.
- The read still tries the card clock, then UTC, then this server's clock. It still stops at 30 seconds. A failed read is not tried again.
- The writer reloads when writer.py is newer than the running process, or when an update asks for a restart. The collector does not need a restart.

## [0.5.118] - 2026-11-25

- After a blank line, the config read looks for one second for the FTP greeting. When no greeting follows, the login is sent anyway.
- The other file names are not tried until a file transfer has been attempted. A timeout on a file name still tries the next minute.
- The read still tries the card clock, then UTC, then this server's clock. It still stops at 30 seconds. A failed read is not tried again.
- The writer reloads when writer.py is newer than the running process, or when an update asks for a restart. The collector does not need a restart.

## [0.5.117] - 2026-11-25

- After a blank line, the config read waits 15 seconds for the FTP greeting. A greeting that is already there returns at once.
- When that greeting does not arrive, the other file names are not tried. A timeout on a file name still tries the next minute.
- The read still tries the card clock, then UTC, then this server's clock. It still stops at 30 seconds. A failed read is not tried again.
- The writer reloads when writer.py is newer than the running process, or when an update asks for a restart. The collector does not need a restart.

## [0.5.116] - 2026-11-24

- A config read quotes the first line when that line is not an FTP reply. The password and any address in the line are left out.
- A blank line before the greeting is skipped, so the following greeting can be read.
- The read still tries the card clock, then UTC, then this server's clock. It still stops at 30 seconds. A failed read is not tried again.
- The writer reloads when writer.py is newer than the running process, or when an update asks for a restart. The collector does not need a restart.

## [0.5.115] - 2026-11-24

- A failed config read records every file name it tried, whether the card clock was read, and where the transfer stopped. A closed connection, a timeout, and an FTP reply stay distinct. The password is left out.
- The read still tries the card clock, then UTC, then this server's clock. It still stops at 30 seconds. A failed read is not tried again.
- The writer reloads when writer.py is newer than the running process, or when an update asks for a restart. The collector does not need a restart.

## [0.5.114] - 2026-11-24

- Power, Vendors stores CyberPower onboarding defaults. A vendor zip must contain one firmware file and one data file. The update notes stay with that package.
- Add default UPS uses those settings. It signs in with the factory account. When the card asks for a new administrator name, it answers with the Web/SSH/FTP login saved on the UPS. When the card opens at the command prompt, it sets that login there.
- A confirm password that was entered incorrectly is answered once more. A second rejection stops the job. The password is left out of the quoted card text.
- Firmware updates only when the minimum-firmware switch is on and the card is older than the selected package. A newer card stays on its current firmware. If the version cannot be read, the update is not started.
- The default profile keeps the card IP address, gateway, subnet mask, hostname, and MAC address. The battery replacement date is today only when that switch is on.
- The three switches start off. Apply config profile uses the same login check. It does not update firmware and it does not set the battery date.
- Signed-in pages use app.css?v=layout19. Login stays layout6.
- The writer reloads when writer.py is newer than the running process, or when an update asks for a restart. The collector does not need a restart.

## [0.5.113] - 2026-11-24

- Apply config profile with the factory login checked signs in with the saved Web/SSH/FTP login when the factory password no longer works. It then enables FTP and signs out.
- It waits up to 3 minutes for FTP. It tries the saved login and, when the account just changed, the factory login.
- A failed FTP wait is not tried again. A retry would sign in with the factory password after the card had already replaced it.
- Assign a Web/SSH/FTP login on the UPS before the job. The saved login must not be the factory account. Leave the factory login checked for the card that already replaced that password.
- The card still keeps its own IP address, gateway, subnet mask, hostname, and MAC address. The card reboots after the profile is written.
- The writer reloads when writer.py is newer than the running process, or when an update asks for a restart. The collector does not need a restart.

## [0.5.112] - 2026-11-23

- Apply config profile with the factory login checked waits until the card asks for a new administrator name. It answers with the Web/SSH/FTP login saved on the UPS. It does not press Enter before the card asks. That Enter is a blank name, and the saved password then lands in the wrong field.
- It waits again before the confirmation. The card may print both questions together. A second line sent in the same burst is read into the first field, so the confirmation does not match.
- A real refusal still fails once. The job quotes what the card printed, such as Admin Confirm Password has been entered incorrectly. The password is left out of that quote. The failure is not tried again.
- Assign a Web/SSH/FTP login on the UPS before the job. The saved login must not be the factory account.
- The card still keeps its own IP address, gateway, subnet mask, hostname, and MAC address. The card reboots after the profile is written.
- The writer reloads when writer.py is newer than the running process, or when an update asks for a restart. The collector does not need a restart.

## [0.5.111] - 2026-11-23

- Apply config profile with the factory login checked sends the saved Web/SSH/FTP password again when the card asks for it a second time. That second prompt is the confirmation. The card may say New Password again.
- A real refusal fails once. The job quotes what the card printed, such as Password Error. The password is left out of that quote. The failure is not tried again.
- Assign a Web/SSH/FTP login on the UPS before the job. The saved login must not be the factory account.
- The card still keeps its own IP address, gateway, subnet mask, hostname, and MAC address. The card reboots after the profile is written.
- The writer reloads when writer.py is newer than the running process, or when an update asks for a restart. The collector does not need a restart.

## [0.5.110] - 2026-11-23

- Apply config profile with the factory login checked answers the first SSH prompt for a new administrator name. That name and password are the Web/SSH/FTP login saved on the UPS. Assign that login before the job. The saved login must not be the factory account.
- The writer then enables FTP, signs out, and reads the card over FTP. The later read uses the new login when the card asked for a new name. A card that opens at the command prompt keeps the factory login for that read.
- Turn the factory login off when the card already has its own login. That path does not change the FTP service or the administrator name.
- The card still keeps its own IP address, gateway, subnet mask, hostname, and MAC address. The card reboots after the profile is written.
- The writer reloads when writer.py is newer than the running process, or when an update asks for a restart. The collector does not need a restart.

## [0.5.109] - 2026-11-23

- Apply config profile with the factory login checked signs in over SSH, enables FTP, signs out, and then reads the card over FTP. A new card leaves FTP disabled until that step.
- The factory login stays on by default. Turn it off to sign in with the Web/SSH/FTP login saved on the device. That path does not change the FTP service.
- The card still keeps its own IP address, gateway, subnet mask, hostname, and MAC address. The card reboots after the profile is written.
- The writer reloads when writer.py is newer than the running process, or when an update asks for a restart. The collector does not need a restart.

## [0.5.108] - 2026-11-23

- The writer tries the card clock, then UTC, then this server's clock when it reads a UPS config over FTP. A file name that is not the card's current minute waits out the FTP timeout. That timeout no longer skips the later names.
- This read does not open the card website. A website TLS timeout is no longer stored as the job error.
- The read still stops at 30 seconds. A failed read is not tried again.
- The writer reloads when writer.py is newer than the running process, or when an update asks for a restart. The collector does not need a restart.

## [0.5.107] - 2026-11-23

- The writer reads a UPS config over FTP. Firmware 1.4.0 and later builds a file named for the current minute. The website Save is used only when FTP does not return that file.
- The read stops at 30 seconds. A failed read is not tried again. Nothing is written while that step is still running.
- A writer start closes a job left Running. That job is marked failed. Run Apply config profile again after the new writer is loaded.
- SCP still uploads the config. An SCP download of the save file is not used.
- The writer reloads when writer.py is newer than the running process, or when an update asks for a restart. The collector does not need a restart.

## [0.5.106] - 2026-11-21

- An in-app update stops the writer before it copies a new writer.py. The previous reload copied the file while the program still had it open, so the copy failed and the old program started again.
- Apply config profile from 0.5.105 runs after that new program is loaded. The line writer starting version= reads the version file. A file named writer.py.backaisle-new means the new program has not replaced the old one yet.
- The collector restarts only when collector.py is newer. The writer reloads when writer.py is newer, or when an update asks for a restart.

## [0.5.105] - 2026-11-21

- Inventory and a UPS device page have Apply config profile. Check the UPS rows, or open that UPS, and choose the profile.
- Add default UPS still adds a new address. An address already in inventory is left as it is. Open that UPS and apply a profile there.
- The card reboots. It keeps its own IP address, gateway, subnet mask, hostname, and MAC address. SNMP and trap addresses in the profile are written.
- The factory card login stays on when the card has not been changed. Turn it off to sign in with the Web/SSH/FTP login saved on the device. Type APPLY CONFIG to queue the job.
- People who can edit the organization or open Fleet Writes see the button. A switch, router, or patch panel cannot be used. A push from Fleet Writes still uses the lab unit until AllowMultiWrite is on.
- The writer reloads when writer.py is newer than the running process. The collector does not need a restart.

## [0.5.104] - 2026-11-21

- A new UPS provision signs out of the card before each web login and again when the job ends. The card allows one web session, so a second sign-in from the same job was refused even when no browser was open.
- The profile is still applied over SCP. That step does not keep the web session.
- The writer reloads when writer.py is newer than the running process. The collector does not need a restart.

## [0.5.103] - 2026-11-21

- A UPS device page has Create config profile. Inventory has the same button for the checked UPS rows. Each pull reads that card and stores a profile. The file stays outside the website.
- The profile is named from the hostname on Inventory. The device page asks for a name. It appears on Organization, Config profiles when the job succeeds.
- People who can open Fleet Writes see the button. A switch, router, or patch panel cannot be used. Pushing a profile still uses the lab unit until AllowMultiWrite is on.
- The writer reloads when writer.py is newer than the running process. The collector does not need a restart.

## [0.5.102] - 2026-11-17

- Inventory has Add default UPS for people who can edit the organization. It opens the same wide dialog that used to sit on Organization, Config profiles.
- The dialog adds the UPS and queues the provision job. A bad IP or an address already in inventory is reported on Inventory and does not add a second unit.
- Organization, Config profiles still lists the profiles and can mark the default. That page no longer has the Add default UPS button.
- The collector and the writer do not need a restart.

## [0.5.101] - 2026-11-09

- Tech Mode on a chassis device keeps a short front thumbnail, the name, and the location. The rear picture, meters, and identity facts stay on the desktop page.
- The chassis card leads with a full-width bay list. Each row is at least 52px tall. When the template has a front picture, the drawing follows that list.
- Update Device Image and Install template parts are full-width buttons. The component dialog opens from the bottom, with the label beside the field.
- Signed-in pages use app.css?v=layout18. Login stays layout6.
- The collector and the writer do not need a restart.

## [0.5.100] - 2026-11-09

- A new install and an overlay enable the PHP extensions the current site uses, including GD, when those DLLs are on disk. SQL Server drivers and com_dotnet are enabled only when their DLLs are present.
- A machine with no PHP downloads 8.3.36. An existing C:\PHP is left in place.
- Template pictures and device photos are stored in folders the site can write, including files already there.
- The health check reports whether GD is loaded.
- The collector and the writer do not need a restart.

## [0.5.99] - 2026-11-09

- Saving a component, removing one, or installing a template part builds a front photo of that switch from the empty chassis and the installed part pictures. Update Device Image builds the same photo.
- The template picture stays as it is. The chassis editor keeps the empty chassis. The device page front and the rack front use the new photo. The rear stays the template rear.
- Plug lists include IEC-60320-C20. A posted L620 is still stored as L6-20.
- The collector and the writer do not need a restart.

## [0.5.98] - 2026-11-06

- A switch template stores an empty-chassis picture, bay boxes, and a kit of components. The device page draws those bays. Click a bay for the serial number, warranty, weight, ports, and plug or link text.
- The same bays cover a chassis switch and a stack switch: power supply, supervisor, line card, network module, stacking port, and the fixed faceplate ports.
- Install template parts fills empty bays and leaves serials that are already saved. Chassis weight adds the empty chassis to each installed part. A saved 0 is a real weight. A blank weight is left out of the total.
- Switch height can be set up to 60 U. Component templates are on the Templates page. SNMP does not read these fields yet.
- Signed-in pages use app.css?v=layout17. The collector and the writer do not need a restart.

## [0.5.97] - 2026-11-06

- `sql/maintenance.sql` switches into the database named BackAisle before it creates the maintenance procedure. A query window on master, which is the usual default for sa, no longer stops the script.
- The collector and the writer do not need a restart.

## [0.5.96] - 2026-11-06

- The SQL Agent job BackAisle maintenance checks the database, reorganizes or rebuilds fragmented indexes, and updates statistics that have changed. It does not delete rows. Run `sql/maintenance.sql` again if the 0.5.95 procedure is already installed. The existing schedule stays.
- Old readings are removed only by the collector. Samples are kept for 90 days and hourly readings for 370 days.
- The collector and the writer do not need a restart for this change. Restart the collector if it is still running a build older than 0.5.95.

## [0.5.95] - 2026-11-06

- `sql/maintenance.sql` creates the SQL Agent job BackAisle maintenance. Run it once in the BackAisle database. The job runs at 2:15 AM and deletes old readings, events, cleared alerts, audit rows, notifications, and finished write jobs. It reorganizes indexes and checks the database on Sunday. It does not back up or shrink the database.
- The collector deletes old UPS readings on SQL Server, 4000 rows at a time. A date expression SQL Server rejected had stopped that purge.
- Restart the collector. The writer does not need a restart.

## [0.5.94] - 2026-11-05

- Opening an IDF shows the UPS, router, switch, and patch panel readings for that closet. A low runtime, low capacity, dead poll, on-battery state, climate reading, or open alert is colored. The rack drawing stays under that summary.
- A UPS is drawn on the front and the rear of the rack. The rear view uses the rear picture, and the front picture when no rear picture is stored. Switches, routers, and patch panels still follow the face they were placed on.
- The collector and the writer do not need a restart.

## [0.5.93] - 2026-11-05

- The header groups shared pages apart from UPS tools. Watch holds Alerts and Events. Poll holds SNMP and Models. Power holds UPS fleet, Batteries, Due, and Writes.
- Inventory filters the device list by kind.
- The Events page is titled Events. Due lists UPS units.
- The collector and the writer do not need a restart.

## [0.5.92] - 2026-11-05

- Inventory search sits in the Devices heading, with the department filter and the decommissioned link.
- Apply template, Assign department, and Card settings are heading buttons. Each opens a dialog. The checkbox at the top of the list is the only select-all.
- The collector and the writer do not need a restart.

## [0.5.91] - 2026-11-04

- A profile that already matches UDM-Pro keeps its name and the fields already saved on it. The built-in description, uptime, and WAN and LAN byte counters are added when that OID is not already there.
- The collector and the writer do not need a restart.

## [0.5.90] - 2026-11-04

- Models includes a built-in Ubiquiti UDM-Pro profile. A router uses it when the model contains UDM-Pro, or when that profile is assigned.
- Description and uptime come from the system objects. Uptime is stored in seconds. The RJ45 WAN, the SFP WAN, and the SFP LAN report 64-bit bytes in and bytes out. Those numbers are totals since boot.
- The collector reads the interface name first and keeps a counter only when the name is still eth8, eth9, or eth10.
- The collector reloads when collector.py is newer than the running process. The writer does not need a restart.

## [0.5.89] - 2026-11-03

- Walking a router starts at MIB-2 system, 1.3.6.1.2.1.1. Interface names are a second walk at 1.3.6.1.2.1.2.2.1.2. A UPS walk still starts at 1.3.6.1.2.1.33.
- When nothing answers, the page says so. A router walk names those two MIB-2 roots instead of asking which UPS objects to keep.
- The collector and the writer do not need a restart.

## [0.5.88] - 2026-11-03

- SNMPv3 credentials can be a username and one password. Polls use that password as both the SHA authentication key and the AES privacy key. Those profiles are not written to a UPS card, and they are left out of bulk assign.
- Router is a device kind. A router on a rack needs an IP. The collector reads its name and uptime. The device page shows communication and the last successful poll. The rack tile is blue.
- Settings alert tables use the width of the card, so the email, in-app, and NOC boxes stay in view.
- Restart the collector if it is already running, so a router is polled with the new sign-in. The writer does not need a restart.

## [0.5.87] - 2026-11-03

- Find is on every signed-in page. Press / when you are not typing in a field, press Ctrl+K, or use Find in the header. Matches include devices, IDFs, and racks. Enter opens the highlighted match. When several match and none is highlighted, Enter opens the filtered inventory list.
- Inventory has a search box for host, IP, serial, MAC, model, closet, and the other identity fields. A department filter and show-decommissioned stay applied.
- The collector and the writer do not need a restart.

## [0.5.86] - 2026-11-03

- Opening a device shows its front and rear pictures, the live readings, and the identity details at the top of the page. Pictures come from the device template. A face with no picture stays empty, and the rear is not copied from the front.
- The owning department, card settings, inventory, and thresholds are at the bottom.
- The collector and the writer do not need a restart.

## [0.5.85] - 2026-10-30

- Organization, on the Groups tab, has Add Group and Add IDF. Add Group creates a campus, site, or building, and it can sit at the top. Add IDF creates a closet under a location that already exists.
- The Move a unit list is read completely before location names are filled in, so the Groups page finishes and those buttons can open on SQL Server.
- The collector and the writer do not need a restart.

## [0.5.84] - 2026-10-22

- Admin Server shows the Windows product name, and lists every fixed disk, even when extension=com_dotnet is off.
- Processor load, physical memory, and time since boot still use that extension when it is on. When it is off, the page reads them from Windows. If that read is blocked, time since boot is taken from the workstation service, and processor and memory stay blank until the extension is enabled and the app pool is recycled.
- The collector and the writer do not need a restart.

## [0.5.83] - 2026-10-22

- Admin has a Server section, read when the page opens. It shows the PHP version, operating system, computer name, processor load, physical memory, time since boot, and fixed disks. The drive that holds the site is marked.
- Processor and memory need extension=com_dotnet in the site php.ini. A new install enables that extension when the DLL is present. Recycle the app pool after adding the line to an existing php.ini. The collector and the writer do not need a restart.

## [0.5.82] - 2026-10-19

- Adding a rack to a closet with no UPS left the IDFs page showing a SQL Server connection error, and the dashboard stopped listing closets. The closet name is now read with the rack list, instead of in a second query while that list is still open.
- The collector does not need a restart.

## [0.5.81] - 2026-10-19

- Power events has a Source column. Trap means the card sent an SNMP trap. Poll means the collector read the card. A dash is an older row saved before this column.
- Restart the collector if it is already running, including a trap-only listener, so new events are labeled. The writer does not need a restart.

## [0.5.80] - 2026-10-16

- Card settings sends a name, location, or contact that contains a space as one argument. A job that showed "reset : Reset or reboot Remote Management Card" had signed in and read the card. That line is the card's command help after it rejected the contact. The card was not reset.
- A rejected command is named in the job. Restart the writer if it is already running, so it loads this command. The collector does not need a restart.

## [0.5.79] - 2026-10-16

- Card settings can sign in to CyberPower cards that present an ssh-rsa host key. A job that failed with "no acceptable host key" did not log in and did not change the cards.
- Restart the writer if it is already running, so it loads this host key. The collector does not need a restart.

## [0.5.78] - 2026-10-16

- Card settings keeps the dialog open and shows Queued, then Success or Fail. A blank form, no selected card, or a missing APPLY CARD phrase is an error in the dialog and does not create a job. Writes uses those same words.
- An Identity change sends only the name, location, or contact you fill in. A blank box is left as it is. The word null is not written. If the card clears one of the other fields, the previous value is put back.
- Restart the writer if it is already running, so it loads this check. The collector does not need a restart.

## [0.5.77] - 2026-10-16

- Organization has a Web/SSH/FTP login list, separate from SNMPv3 credentials. Assign one to a device and BackAisle uses it for SSH, the web card, and FTP. The password is stored outside the site. A device with no login still uses UPS_WEB_USER, then the factory login.
- Saving or assigning a login does not change the account on the card and does not change SNMPv3 users. Restart the writer if it is already running, so it loads this lookup. The collector does not need a restart.

## [0.5.76] - 2026-10-16

- Card settings can change the two local logins on a CyberPower card. Administrator is the SSH, web, and FTP login. Viewer is read-only on the web and can be turned on or off. This does not add a third login, and it does not change SNMPv3 users.
- A new password is not written to the job log. After the administrator changes, update UPS_WEB_USER and UPS_WEB_PASS before the next card setting. The card stays up.
- A new unit still signs in with the factory administrator account, cyber / cyber. That pair is separate from the SNMPv3 users. A writer hotfix also copies the factory-login file when the writer needs it.
- Restart the writer if it is already running, so it loads this login. The collector does not need a restart.

## [0.5.75] - 2026-10-15

- Inventory and a CyberPower device page can send one named card setting over SSH. The choices are identity, utility limits, restore timing, and the closet sensor. Blank boxes stay as they are. The card is not rebooted.
- The button is shown only when you can edit at least one CyberPower card. Other brands in a selection are skipped. Simulate stays on until it is cleared. A real change asks for APPLY CARD.
- A fresh install installs the SSH packages into the Python that the scheduled writer and the watchdog both start. A writer hotfix also copies the two new command files when that writer needs them. Outbound TCP 22 to the cards must be allowed.
- Restart the writer if it is already running, so it loads this job. The collector does not need a restart.

## [0.5.74] - 2026-10-15

- Power → SNMP can enable SNMPv3 traps on CyberPower cards. It uses the same configuration write as an SNMPv3 user. One trap receiver is pointed at this server. Other receivers and SNMPv3 users stay as they are.
- The user must already be on the card with SHA and AES. A card that already sends those traps is left alone and is not rebooted. A real change reboots the management card. The UPS stays powered.
- Simulate stays on until it is cleared. A real write asks for ENABLE TRAPS. Restart the writer if it is already running, so it loads this job.

## [0.5.73] - 2026-10-15

- While the collector is running it listens for SNMPv3 traps on UDP 162. Point each card's trap receiver at this server and use the same credentials. A trap opens or clears the same alert a poll would, and the notice goes out without waiting for the next poll. Polling still confirms the condition.
- Communication also covers the management card losing the UPS. UPS overload is a new checkbox and stays off until it is saved. A successful poll does not clear those two. The matching return trap does.
- A fresh install allows inbound UDP 162 for any program, not only the Windows SNMP Trap service, and not only the local subnet. An existing server needs that allow if it is not already there.
- Restart the collector if it is already running, so it loads the listener.

## [0.5.72] - 2026-10-12

- The bronze lockup is removed. Sign-in, the header, and setup use the previous mark again.

## [0.5.71] - 2026-10-12

- The logo is the bronze rack tile, the name BackAisle, and the line IDF MANAGEMENT PLATFORM. Sign-in and setup show that full lockup. The header shows a larger tile beside the name. The white page background is transparent, and the white rack stays solid.
- The setup wizard loads its shared code once, so the welcome page opens instead of stopping before the logo.

## [0.5.70] - 2026-10-12

- Inventory applies a template to the devices that are checked, on the same row as Assign department. It sets the model, height, outlets, credentials, and model profile. When the template has no credentials or model profile, those stay as they are on each device.

## [0.5.69] - 2026-10-09

- Settings is in the header. A person enrolls there for department notices. A Global Admin chooses system problems and device alerts for the whole site. A Department Admin chooses device alerts for that department's devices. Each alert can send email, show an in-app pop-up, and be kept for the future NOC view.
- Group by IDF sends one notice when several devices in the same IDF have the same alert. Leave it off to send a notice for every device.
- Department email goes to the department contact and to people who enroll. Nothing is sent until a box is checked, and alerts that are already open stay quiet.
- Org → Mail sets the mail server, the from address, and the site notification address. A blank password keeps the one already stored.
- Pop-ups appear at the lower right and fade after a few seconds.
- Open the site once after updating so the notification tables are created. Restart the collector if it is already running, so department mail follows these boxes.

## [0.5.68] - 2026-10-09

- The dashboard lists the IDFs on the first page after sign-in. That page opens the same dashboard as the Dashboard link.

## [0.5.67] - 2026-10-09

- The mark is a gold arch, the entrance to the aisle. Sign-in is a centered card with that mark, the name, IDFM, and "The aisle behind the racks."
- Add device can start from a template. The template fills the kind, the model, the height, the outlets, the credentials, and the model profile. A credential chosen on that form overrides the template.
- A device entered by hand can be saved as a template for the next one. Not now keeps the device. Creating a model profile is optional. The match is the full model name. A profile that already uses that name is reused. A new profile has no extra fields yet, and a UPS with a blank model no longer uses the only profile on the site.
- A template can store a model profile. Applying it sets the profile and the credentials when the template has them, and leaves the device's current assignment alone when those links are empty. Adding a device from a rack copies those links and does not move the U you placed.
- Create model profile, on the device page, makes an empty profile from that unit, assigns it, and opens Models so the OIDs can be added.

## [0.5.66] - 2026-10-07

- Models, under Power, is the field list for one kind of device. The first profile is CyberPower UPS and keeps the readings already on the device page. While it is the only profile, every UPS uses it. Assign a profile on the device when a second kind of equipment is added.
- Upload a vendor MIB to name OIDs. Search that list, type an OID, or walk one live unit and check the objects it returned. A walk stays on the branch you type and stops after 40 answers. The MIB is a dictionary, not the poll list.
- An extra field is read on the climate poll and shows on that device only after the card returns a value. Input frequency is the first extra field. Screens that used to say SNMPv3 profile now say SNMPv3 credentials. Config profiles are unchanged.
- Open Models once after updating so the CyberPower profile is created. Restart the collector if it is already running. Poll all scheduled starts its own poll and uses this version without that restart.

## [0.5.65] - 2026-10-03

- Poll all scheduled polls every UPS on the schedule in one click. A long list runs in the background, 24 at a time, and the page comes back right away. Refresh the SNMP page for the collector log. A second click while that poll is running waits. Battery replacement dates fill in as each card answers.
- The Batteries list marks a UPS with no battery replacement date as Not set, and counts how many still need that date on the card. Set the date on the card, then poll, and the date shows in the list.

## [0.5.64] - 2026-10-03

- Battery last-replaced and replace-by come from the CyberPower card. Last replaced is the battery replacement date set in the RMCARD web interface. Replace-by is that date plus the card's recommended battery life. A blank reply does not clear a date already saved. Install stays as you typed it. Restart the collector so the next climate poll fills these in.

## [0.5.63] - 2026-10-03

- BackAisle is branded as IDF Management (IDFM). The header, sign-in page, and setup wizard show a rack mark with a bronze backslash, the aisle behind the equipment. The browser tab uses the same mark.

## [0.5.62] - 2026-10-03

- The Organization IDF tree lists each location on its own row. Edit opens the name, the parent, and the alert hold, and each control says what it does. Remove is a text action inside Edit and asks before it removes a location. A location that still has locations or racks under it stays put.

## [0.5.61] - 2026-10-03

- Pages use the same cards as Users. Each section has a bronze header. Short actions, such as Add device, New group, and Place existing UPS, are buttons on that header and open a dialog. Wider editors stay in the card.
- Organization no longer has an LDAPS tab. LDAPS stays under Admin → Users. Alert hold is a button on the Groups card. The IDF tree shows each location name on one line.

## [0.5.60] - 2026-10-03

- Inventory has a Select all checkbox beside Assign department, and the same checkbox in the table header. It selects every device in the current list. A department filter or Show decommissioned changes that list, and Select all follows it.

## [0.5.59] - 2026-10-03

- A device's department owns it. IDFM Admin and Global Admin assign that department from the device page or from Inventory. Department Admin can add, edit, and decommission only the devices their department owns. A device with no department stays with IDFM Admin and Global Admin.
- Decommission stops polling and keeps the device and its history. Inventory hides those devices until Show decommissioned. Return to service brings one back.
- A Department Admin sees, acknowledges, and clears alerts only for devices their department owns. Alert mail also goes to that department's contact and to active users in the department who have an email, along with the site notification address. Restart the collector so those extra addresses are used.

## [0.5.58] - 2026-10-03

- The Users page is cards with a bronze header. Add department, Add user, Add role mapping, and Add department mapping are buttons on those headers and open a dialog. Edit department and edit user open the same way.
- LDAPS authentication spans the page. Connection, the enterprise CA, and the connection test sit in columns so the form is shorter.

## [0.5.57] - 2026-10-03

- Platform role names are editable. They start as Global Admin, IDFM Admin, Department Admin, and View Only. Save roles keeps a name you change. Restore defaults puts those four names and their original permissions back. The Area column is no longer covered by the table header.

## [0.5.56] - 2026-10-03

- LDAPS can trust an enterprise certificate authority. Upload the root, and an intermediate if you have one, exported from AD Certificate Services as PEM, Base-64 .CER, or DER. The file stays in the site data folder, outside the web site. After it is saved, turn certificate checks back on.
- Default Role applies only when a new directory user signs in and “Require a mapped security group” is off, or no role maps exist yet. A matching security group still sets the role. Someone who already has an account keeps their current role when no group matches.
- Test connection checks the directory with the values on the form. It does not create a user. A newly chosen certificate is used after Save.

## [0.5.55] - 2026-10-03

- Admin has a Users page for LDAPS sign-in, departments, local users, and platform roles. Active Directory security groups can set a person's role and department at sign-in. Global Admin still has the whole site. Data Center Admin can change racks, inventory, SNMP, and fleet writes. Department Admin can change devices in their own department. Viewer stays read-only.

## [0.5.54] - 2026-09-24

- UPS polls were calling cards unreachable when PowerPanel still got a reply. The status request waited 1 second and did not retry, and a slow sensor read could cancel a poll that already had battery and output data. Status now waits 3 seconds, retries once, and keeps that card's SNMP session. Temperature is read on the 5-minute pass and cannot by itself raise an unreachable alert. A card that truly does not answer still alerts after three failed polls.

## [0.5.53] - 2026-09-24

- Alerts has Ack all and Clear all. Ack all marks every open alert acknowledged. Clear all removes every open and acknowledged alert from the list. Already cleared alerts are left alone.

## [0.5.52] - 2026-09-24

- The dashboard has a Tech Mode switch for a tablet layout. Admin and Templates leave the navigation. An IDF shows a larger Add rack form, and a rack has a tappable U grid for placing a UPS, switch, or patch panel.

## [0.5.51] - 2026-09-24

- UPS templates now have a plug type, a count of output outlets, data ports, and environmental ports. The outlet count adds one line per output, numbered from 01, and each line has its own plug type and label. Those fields are stored when the template is saved. Open Templates once after updating so the new columns are added.

## [0.5.50] - 2026-09-24

- Clicking an empty rack U went to `/rack?...`, which IIS has no rewrite for, so it 404s. Those links now go to `rack.php`, the same way the rest of the site does.

## [0.5.49] - 2026-09-24

- PowerPanel re-import no longer fails on SQL Server with "text is incompatible with int". Group and device ids are bound as integers. A missing group does not clear one that is already set.

## [0.5.48] - 2026-09-24

- Org is where the IDF tree is added, renamed, moved, and removed. The IDFs page only displays that tree. Group parent ids from SQL Server are read as numbers, so closets show under their campus. Uploading the PowerPanel profile.zip again rewrites each IDF's parent and points each UPS at that IDF.

## [0.5.47] - 2026-09-24

- Hottest IDFs and Highest power IDFs stayed on "No readings yet" because those queries required a group id and a SQL Server LIMIT that did not survive translation. They are now built from the same polled UPS rows as the IDF table, including closets stored only as a UPS hostname.

## [0.5.46] - 2026-09-23

- Climate rows were still one per UPS. SQL Server column names did not match, so the IDF id was ignored, and `idf_closet` is the UPS hostname (`DMC-UPS-01`). Rows now group by that hostname stem (`DMC`). If any UPS in the stem is flagged or has a real reading, the others drop off. A stored 0 is shown as no reading, not a bare °F.

## [0.5.45] - 2026-09-23

- Climate no longer shows "attached" with a bare °F or % when the stored value is 0 or missing. A UPS counts as the IDF sensor only when it has a real temperature or humidity. Sibling UPS stay listed until that happens, then drop off. A sensor name or table-size counter alone does not mark the probe attached.

## [0.5.44] - 2026-09-23

- Climate was one row per UPS hostname, so the other units in an IDF never dropped off after a sensor reading. Rows now group by the PowerPanel IDF. When any UPS in that IDF has a temperature or humidity, the rest of that IDF is hidden. Legacy EnviroSensor scalars and table index 2 are polled too, which is what PowerPanel still shows on older cards.

## [0.5.43] - 2026-09-22

- One-device poll on SQL Server logged `julianday is not a recognized built-in function` from alert housekeeping and pasted that into the poll toast. Alert age now uses DATEDIFF on SQL Server. The toast shows the device poll failure, not the housekeeping query.

## [0.5.42] - 2026-09-22

- Dashboard temperature and humidity averages no longer treat a missing reading as 0. SQL Server was storing a PHP null as 0 in the sample row, and the hourly average included those zeros. The graph and the hottest-IDF list skip null and 0. New polls store a real null when the probe did not answer.

## [0.5.41] - 2026-09-22

- About half the EnviroSensor readings were still missing. A timed-out group request was abandoned, so a slow card never got a temperature-only retry. Temperature, unit, and humidity are read first and retried one OID at a time. Optional name and contact OIDs stay on the 5-minute climate pass and cannot drop a reading already in hand. The collector uses up to 24 workers, which covers about 150 UPS on a 60-second status interval.

## [0.5.40] - 2026-09-22

- Climate showed one UPS because a CyberPower multi-get that hits an unsupported OID returns `noSuchName` and blank values for the temperature OID in that same request. The collector treated that as success and never read the probe. It now retries each sensor OID on its own. Temperature is requested before the optional name and contact OIDs.

## [0.5.39] - 2026-09-22

- Climate readings were kept for only the fastest UPS. The enviro GET used a 1 second timeout, and the next UPS poll stored a blank sample that hid the last real temperature. Sensor reads now get up to 4 seconds on the climate pass, a failed sensor GET does not erase the last reading, and the climate page shows the latest sample that actually has a temperature.

## [0.5.38] - 2026-09-22

- Climate is one row per IDF, from the UPS that has the ENVIROSENSOR. Other UPS in that closet are not listed. A probe counts as attached when temperature or humidity is read, not only when the name OID is present. A poll that never reaches the sensor OIDs no longer marks the closet absent. EnviroSensor timeouts do not fail the UPS poll.

## [0.5.37] - 2026-09-22

- SNMP Last OK / State: SQL Server was returning `is_simulated` and device ids as the text `"0"`. Python treated that as simulated, the fake poll crashed, and every unit stayed Degraded with no Last OK. Numbers are coerced, a real success is stored before the sample insert, and the poll toast reports collector ok/fail. The row shows the last error when state is not ok.

## [0.5.36] - 2026-09-21

- Job page can cancel a queued or running write (type STOP JOB). Remaining queued/running units become cancelled; ok and fail stay. Writer 0.5.36 stops taking new units when the job is cancelled. `scripts/Cancel-StuckWriteJobs.ps1` stops the writer process and marks those jobs cancelled.

## [0.5.35] - 2026-09-21

- Fleet config and SNMPv3 writes run several cards at once (default 4, `WRITE_WORKERS`, max 8). One card is never written by two workers. Transient login/connect/SCP/FTP failures retry (default 2 extra tries, `WRITE_RETRIES`). Firmware stays one card at a time.

## [0.5.34] - 2026-09-21

- Job pull step records `writer=VERSION` so an old in-memory writer is obvious. In-app Update sets `restart_writer.flag`; watchdog recycles writer.py when the file is newer than the process. `scripts/Restart-BackAisleWriter.ps1` copies collector files from jsDelivr and restarts the task.

## [0.5.33] - 2026-09-18

- RMCARD allows one web login. SNMPv3 push keeps that session from pull through HTTP restore (no second login on error.html). Logout after the target. Busy-page error tells you to close the UPS browser tab.

## [0.5.32] - 2026-09-18

- Lab-tested on the lab card: pull, SNMPv3 slot overlay, FTP restore, re-pull. Slot 1 left intact; empty slot 2 took the new user.
- Web session uses HTTPS when 443 is open, HTTP when 443 is refused (WinError 10061).
- SNMPv3 AUTHTYPE/PRIVTYPE/STATUS write numeric codes (2/2/1), not SHA/AES/enable.
- Login finishes the full auth-counter dance (early stop landed on error.html).
- SCP dest is `user@host:` (local file named `YYYY_MM_DD_HHMM.txt`). A remote filename makes the card drop the session. CTR and CBC ciphers, ed25519/ssh-rsa. Restore falls back SCP → FTP → HTTP.

## [0.5.31] - 2026-09-18

- RMCARD SCP uses aes128-ctr/aes256-ctr. After restore, wait for HTTPS not FTP (FTP often stays off). Pull retries 3 times.

## [0.5.30] - 2026-09-18

- RMCARD SCP allows ssh-rsa host keys (OpenSSH vs CyberPower). HTTP restore if SCP fails. stop_on_error=0 is not treated as true.

## [0.5.29] - 2026-09-18

- Simulate flag: SQL Server '0' is not treated as true. RMCARD web session always logs out after pull (one login at a time).

## [0.5.28] - 2026-09-18

- Write job header status counts per-target rows (SQL Server COUNT alias was marking all-ok SNMPv3 jobs as fail)

## [0.5.27] - 2026-09-18

- Treat CyberPower factory SNMPv3 names (cyber snmpv3 user1–4) as empty slots. Real users (opmanager, site-ops, backaisle, …) are never overwritten.

## [0.5.26] - 2026-09-18

- SNMPv3 slot parse: do not treat the 3 in snmpv3 as the slot index. Empty slots get cloned key names from an occupied slot.

## [0.5.25] - 2026-09-18

- SNMPv3 card write uses profile/web login or factory cyber/cyber (no KeyError UPS_WEB_USER). One UPS failure does not leave the rest queued.

## [0.5.24] - 2026-09-18

- Write job page auto-refreshes while queued/running. SNMP toast links to that page (no second toast when the writer finishes).

## [0.5.23] - 2026-09-18

- SQL Server: never call PDO lastInsertId() (ODBC IM001). Use @@IDENTITY via ba_last_id().

## [0.5.22] - 2026-09-18

- SNMPv3 RMCARD slot write is not lab-gated (PUSH SNMPV3 / Simulate). Config and firmware writes still require AllowMultiWrite.

## [0.5.21] - 2026-09-18

- Write SNMPv3 onto CyberPower RMCARD: 4 slots, never overwrite a different username; empty slot or matching user only; ACL keep vs NMS IP; simulate first

## [0.5.20] - 2026-09-18

- SNMP page: bulk assign SNMPv3 profile to selected UPS, schedule, all UPS, or IDF group
- Check for updates: jsDelivr LATEST first, GitHub 3s timeout (no 45s hang)

## [0.5.19] - 2026-09-18

- PHP SQL bridge: do not fetch rows after DELETE/INSERT (ODBC invalid cursor). SQL Server upserts instead of SQLite ON CONFLICT.

## [0.5.18] - 2026-09-18

- Collector SQL: use PHP PDO (same as the website) via sql_bridge.php when pyodbc returns empty HY000 under IIS

## [0.5.17] - 2026-09-18

- SNMP page reads only the last 32 KB of collector.log (a full-file read exhausted 256 MB PHP memory)

## [0.5.16] - 2026-09-18

- SNMP page is a standalone entry (like the dashboard) so IIS cannot hide the error behind a blank 500. Device list no longer joins samples.

## [0.5.15] - 2026-09-18

- SNMP page: do not exec tasklist/schtasks from IIS (FastCGI 500). SQL Server last-sample uses OUTER APPLY. Cell values accept SQL datetime objects.

## [0.5.14] - 2026-09-18

- TLS for updates matches ColdAisle: search php.ini / PHP extras / config/cacert.pem, auto-download Mozilla CA on first SSL failure, Install CA certificates writes config/cacert.pem with verify off only for that bootstrap URL.

## [0.5.13] - 2026-09-18

- Apply does not abort if the application-files zip is empty (IIS-locked files). ZipArchive falls back to addFromString.

## [0.5.12] - 2026-09-18

- Apply/backup: do not run SQLite `PRAGMA wal_checkpoint(TRUNCATE)` against SQL Server (ODBC 156)

## [0.5.11] - 2026-09-18

- PHP Check uses Windows native CA store (CURLSSLOPT_NATIVE_CA). OpenSSL does not see OS roots on this host; that was HTTP 0 / issuer certificate (20).

## [0.5.10] - 2026-09-18

- Check/Apply fall back to `curl.exe --ssl-no-revoke` when the PHP curl extension is missing or fails (IIS php.ini vs CLI php.ini)

## [0.5.9] - 2026-09-18

- Check for updates takes the newest of GitHub releases, GitHub tags, jsDelivr catalog, VERSION, and LATEST. It no longer stops at the first source (a stale GitHub latest or lagging catalog hid 0.5.8).

## [0.5.8] - 2026-09-17

- SNMP page: do not write Task Scheduler stderr into IIS FastCGI (empty HTTP 500). SQL Server uses TOP instead of LIMIT for last sample.

## [0.5.7] - 2026-09-17

- Collector SQL connect: use the same config.php credentials PHP uses (writable runtime JSON), ODBC after connect not autocommit-in-connect, brace PWD, try SqlPassword and the legacy SQL Server driver. Connect before loading pysnmp/cryptography.

## [0.5.6] - 2026-09-17

- Check for updates uses GitHub releases/tags first (same as ColdAisle). jsDelivr is only a fallback if GitHub fails.

## [0.5.5] - 2026-09-17

- Admin Check for updates: remove the sticky nav overlay toast. In-page banner matches ColdAisle (transparent green when current, transparent blue when an update is available, transparent red on error)

## [0.5.4] - 2026-09-17

- Check for updates no longer stops at the first missing jsDelivr patch tag (a 404 on 0.5.2 hid 0.5.3)

## [0.5.3] - 2026-09-17

- Admin Update matches ColdAisle: Check then Apply from the page. jsDelivr first (GitHub zip is often a proxy page here). IIS file replace uses the same locked-file staging as ColdAisle. Apply fails closed if VERSION on disk does not match the target.

## [0.5.2] - 2026-09-17

- Collector SQL Server (pyodbc) matches PHP/PDO: do not brace SERVER, retry Encrypt/Trust and TCP, refresh collector.json before a poll from Admin

## [0.5.1] - 2026-09-17

- Admin Check for updates probes jsDelivr `VERSION` at newer git tags (does not stop at a stale jsDelivr catalog, cached `@main`, or GitHub latest alone)
- Overlay tries newest jsDelivr version first (no longer applies 0.4.9 when a newer tag exists)

## [0.5.0] - 2026-09-17

- SNMP page: poller status, Windows tasks, scheduled devices, poll one / poll selected / poll all, add to schedule

## [0.4.9] - 2026-09-17

- Overlay stops the IIS app pool, copies with [IO.File]::Copy, and verifies VERSION on disk (fixes silent no-op when PHP files were in use)

## [0.4.8] - 2026-09-17

- Overlay refuses a jsDelivr tree older than 0.4.8 (stops @main from leaving production on 0.4.3)

## [0.4.7] - 2026-09-17

- Production overlay uses the latest jsDelivr **version tag** (not cached @main). Admin check shows a yellow toast and a flash banner.

## [0.4.6] - 2026-09-17

- Production overlay: `scripts/Update-BackAisle.ps1` pulls application files from jsDelivr without wiping the database, config, or php.ini

## [0.4.5] - 2026-09-17

- Admin update check shows a result on the same page; if GitHub is blocked it uses jsDelivr for version and apply

## [0.4.4] - 2026-09-17

- Edit SNMPv3 profiles; bulk-assign a profile to a location (or all UPS); templates can carry an SNMPv3 profile
- PowerPanel import reads PascalCase JSON and nested groups (IDF closets)
- IDF category links use /idfs.php (no more 404)

## [0.4.3] - 2026-09-17

- Org tabs and other in-app links use `*.php` (PowerPanel import was 404 at `/org?tab=import`).
- SQL Server settings upsert (Admin no longer uses SQLite `ON CONFLICT`).

## [0.4.2] - 2026-09-17

- PowerPanel import uses PHP/PDO (no IIS pyodbc). SQL passwords may contain punctuation.
- If GitHub zip is blocked, installer fetches the tree from jsDelivr. `.grok/` is not in the repo.

## [0.4.1] - 2026-09-17

- Installer download fail-closed: refuse OpenDNS/HTML, jsDelivr first, zip magic-byte check. PowerShell_QC gate.

## [0.4.0] - 2026-09-17

- Installer targets a fresh IIS **Default Web Site** on HTTP :80 and HTTPS :443 (self-signed cert if needed). App pool remains `BackAisle`. Files stay in `C:\inetpub\BackAisle`. No assumption that another product owns port 80.

## [0.3.2] - 2026-09-14

- After login, redirect to /index.php (not /). Index errors are shown as text instead of a blank 500. Port 80 is optional via -HttpPort 80 when Default Web Site is unused.

## [0.3.1] - 2026-09-14

- Register the PHP FastCGI handler after writing web.config so replacing web.config cannot wipe *.php mappings (IIS 404 on login.php)

## [0.3.0] - 2026-09-14

- IIS routes are real `*.php` files (login.php, fleet.php, ...). URL Rewrite is no longer required, so /login is not a 404.

## [0.2.9] - 2026-09-14

- Restore front-controller rewrite (no handlers in web.config) so /login and /fleet are not 404
- Physical /login.php fallback; PowerPanel import uses real python.exe via proc_open and surfaces stderr

## [0.2.8] - 2026-09-14

- IIS 500.19 (0x80070021): site `web.config` no longer contains `<handlers>` or `<rewrite>` (locked/missing module). PHP handler is registered at the site; handlers section is unlocked.

## [0.2.7] - 2026-09-14

- IIS FastCGI 500 with empty body: duplicate `extension=` lines wrote "already loaded" to stderr; FastCGI treats stderr as 500. php.ini no longer reloads extensions; FastCGI stderrMode IgnoreAndReturn200.

## [0.2.6] - 2026-09-14

- Setup no longer fails as a blank HTTP 500: php.ini last-wins overrides, site session dir, display_errors on setup, `/health.php`, `Repair-BackAisle-Iis.ps1`

## [0.2.5] - 2026-09-14

- Collector watch task uses a 3650-day repetition (not TimeSpan.MaxValue, which Task Scheduler rejects as P99999999DT23H59M59S)

## [0.2.4] - 2026-09-14

- NTFS grants use `IIS APPPOOL\BackAisle` (not the bare pool name). icacls stderr no longer aborts the install.

## [0.2.3] - 2026-09-14

- Ignore the Microsoft Store `WindowsApps\python.exe` stub; install CPython 3.12 from python.org when no real interpreter is present

## [0.2.2] - 2026-09-14

- PHP download no longer trusts a HEAD 302 on windows.php.net (8.3.32 left /releases/ and 404s). Tries the 8.3 latest zip, archives, then releases.json, and only accepts a real ZIP.

## [0.2.1] - 2026-09-14

- Installer is ASCII + UTF-8 BOM so Windows PowerShell 5.1 does not treat em-dashes as `"` and fail to parse
- Downloads retry with curl `--ssl-no-revoke` (CRYPT_E_NO_REVOCATION_CHECK on locked-down networks)
- Zip fetch tries `codeload.github.com` before `github.com`

## [0.2.0] - 2026-09-14

- Windows installer (`Install-BackAisle.ps1`) modeled on ColdAisle: IIS roles, VC++, PHP, ODBC 18, URL Rewrite, Python, own site on :8080
- Web setup wizard (`/setup.php`): SQLite or SQL Server, first admin, **restore site backup**, **PowerPanel profile.zip import**
- SQL Server schema (`sql/schema.sql`) and collector ODBC support via `config/collector.json`

## [0.1.0] - 2026-09-14

First public release of BackAisle, an IDF infrastructure product (network racks, UPS SNMPv3 monitoring, closet climate). Independent of ColdAisle.

- Dashboard with campus-wide power, temperature, and humidity charts and an IDF list
- EIA-310 rack elevations; UPS, switch, and patch-panel placement on U units
- Device templates (apply manufacturer, model, U height, ports)
- SNMPv3 authPriv collector with a worker pool so slow cards do not stall the fleet
- Organization tree, SNMPv3 credential profiles, PowerPanel profile import
- Fleet config/firmware writer (lab-gated until AllowMultiWrite)
- Admin GitHub updates from sabap/BackAisle: check, full site backup (`backaisle-site_…`) plus application-files zip, overlay, schema ensure, restore
