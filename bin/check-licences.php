<?php
/**
 * Licence check for Composer dependencies (standard B14, issue #15).
 *
 * Reads `composer licenses --format=json` and fails if any installed package uses a
 * licence that is not on the approved list. The approved list is the one in
 * standard B14: MIT, BSD-2-Clause, BSD-3-Clause, Apache-2.0, ISC, zlib, Unlicense
 * and CC0-1.0. Anything else needs the owner's approval first, after which it is
 * added to ALLOWED below in the same change as its THIRD-PARTY-NOTICES.md entry.
 * Docs: https://getcomposer.org/doc/03-cli.md#licenses
 *
 * Usage: composer licenses --format=json | php bin/check-licences.php
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1); // Reject silent type juggling

// Licences approved without asking (B14.1).
const ALLOWED = ['MIT', 'BSD-2-Clause', 'BSD-3-Clause', 'Apache-2.0', 'ISC', 'zlib', 'Unlicense', 'CC0-1.0'];

$input = stream_get_contents(STDIN); // Everything piped in from composer
if ($input === false || trim($input) === '') { // Nothing arrived
    fwrite(STDERR, "FAIL: no licence data on standard input.\n");
    exit(1);
}
$data = json_decode($input, true, 512, JSON_THROW_ON_ERROR); // Parse, throwing on bad JSON
$bad = []; // Packages with an unapproved licence
if (isset($data['dependencies']) === true) { // Use isset instead of ?? (B7.2)
    $dependencies = $data['dependencies'];
} else { // No dependencies listed
    $dependencies = [];
}
foreach ($dependencies as $name => $info) { // Check each installed package
    $licences = $info['license']; // List of licence identifiers for this package
    $ok = false; // Whether at least one licence is approved (an "or" choice is allowed)
    foreach ($licences as $licence) { // Look at each licence the package offers
        if (in_array($licence, ALLOWED, true) === true) { // It is on the approved list
            $ok = true;
        }
    }
    if ($ok === false) { // None approved
        $bad[] = $name . ' (' . implode(', ', $licences) . ')';
    }
}
echo count($dependencies) . " package(s) checked.\n";
if (count($bad) > 0) { // Something is not approved
    foreach ($bad as $line) { // Report every one
        echo 'FAIL: unapproved licence: ' . $line . "\n";
    }
    exit(1);
}
echo "OK: every dependency uses an approved licence.\n";
exit(0);
