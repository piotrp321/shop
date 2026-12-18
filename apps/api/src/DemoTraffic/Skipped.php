<?php

declare(strict_types=1);

namespace App\DemoTraffic;

/**
 * An action given up before any command, because its subject is not free for the simulator (a customer with goods in
 * the cart, no product to buy).
 */
final class Skipped extends \RuntimeException
{
}
