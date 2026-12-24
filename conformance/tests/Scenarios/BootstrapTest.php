<?php

// Bootstrap, on-demand loading and log retention of protocol.md.

it('streams the instant rows of the requested groups and ends with the cursor and the groups')->skip('L6 (#9) turns this on.');

it('loads the rows of a partial model by its index key, only in the user\'s groups')->skip('L6 (#9) turns this on.');

it('answers a pull whose cursor is older than the retention with a reset')->skip('L6 (#9) turns this on.');
