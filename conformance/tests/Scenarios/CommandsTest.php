<?php

// Commands of protocol.md. The fixture app defines its commands with L5.

it('runs the commands of one device in seq order, whatever order they arrive in')->skip('L5 (#8) turns this on.');

it('runs a resent command id once and returns its stored status')->skip('L5 (#8) turns this on.');

it('refuses a command with an unknown name as validation')->skip('L5 (#8) turns this on.');
