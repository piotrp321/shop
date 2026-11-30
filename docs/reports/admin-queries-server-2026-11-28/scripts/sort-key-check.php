<?php
// PERF-7, one shared index: is the proposed sort key of the panel (hex of the ICU sort key of `und-u-ka-shifted`, then hex
// of the UTF-8 bytes of the name as the tie-break) ordered exactly as PostgreSQL orders `name` (en_US.utf8, glibc)?
// Reads the names in the order of PostgreSQL (ORDER BY name, id) from stdin, one per line, and counts the adjacent pairs
// whose keys are not in that order. Also prints the average length of the key (the cost of the field).
$collator = new Collator('und-u-ka-shifted');
$previous = null;
$pairs = $inverted = $bytes = 0;
$examples = [];
while (false !== ($line = fgets(STDIN))) {
    $name = rtrim($line, "\n");
    $key = bin2hex($collator->getSortKey($name)).bin2hex($name);
    $bytes += strlen($key);
    if (null !== $previous) {
        ++$pairs;
        if (strcmp($previous[1], $key) > 0) {
            ++$inverted;
            if (count($examples) < 5) {
                $examples[] = $previous[0].' > '.$name;
            }
        }
    }
    $previous = [$name, $key];
}
printf("pairs %d, inverted %d, average key %.1f bytes\n%s\n", $pairs, $inverted, $bytes / max(1, $pairs + 1), implode("\n", $examples));
