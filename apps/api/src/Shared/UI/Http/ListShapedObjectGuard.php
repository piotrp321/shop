<?php

declare(strict_types=1);

namespace App\Shared\UI\Http;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Refuses a JSON body with an object whose keys are "0" … "n" in order. Decoded to PHP, such an object is the same
 * list as a JSON list, so a list sent as an object (`"expectedLines": {"0": …}`) would pass every check of the request
 * class. No request body of the API has a map with such keys (the only map, the filters of an export, is keyed by
 * filter names), so the object is a violation at its path (NOT_A_LIST, true also where an object is expected), a 422
 * like every other violation of a body. An empty object stays: it is the same array as an empty list, and the request class judges it.
 *
 * It runs before the readers of #[MapRequestPayload] and #[RequiredKeysBody] (priority -10100) and after the checks of
 * attributes such as #[IsGranted] (-10000) and of #[ExistingDeliveryMethod] (-10050), so a 403 or a 404 still comes
 * first. A body that is not JSON or does not parse is
 * left to the readers (415, 400).
 */
final readonly class ListShapedObjectGuard implements EventSubscriberInterface
{
    public const string NOT_A_LIST = 'Obiekt o kluczach 0, 1, … nie jest dozwolony: listę podaj jako tablicę JSON.';

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::CONTROLLER_ARGUMENTS => ['onKernelControllerArguments', -10075]];
    }

    public function onKernelControllerArguments(ControllerArgumentsEvent $event): void
    {
        $request = $event->getRequest();
        if ('json' !== $request->getContentTypeFormat() || !self::readsBody($event->getArguments())) {
            return;
        }
        try {
            $data = json_decode($request->getContent(), false, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return;
        }

        $path = self::listShapedObjectIn($data, '');
        if (null !== $path) {
            throw new UnprocessableEntityHttpException(previous: new ValidationFailedException($data, new ConstraintViolationList([new ConstraintViolation(self::NOT_A_LIST, self::NOT_A_LIST, [], $data, $path, null)])));
        }
    }

    /**
     * @param array<array-key, mixed> $arguments
     */
    private static function readsBody(array $arguments): bool
    {
        foreach ($arguments as $argument) {
            if ($argument instanceof PendingBody || $argument instanceof MapRequestPayload) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return string|null the property path of the first object with the keys "0" … "n" (`''` for the body itself)
     */
    private static function listShapedObjectIn(mixed $value, string $path): ?string
    {
        if (\is_array($value)) {
            foreach ($value as $index => $item) {
                $found = self::listShapedObjectIn($item, \sprintf('%s[%d]', $path, $index));
                if (null !== $found) {
                    return $found;
                }
            }

            return null;
        }
        if (!$value instanceof \stdClass) {
            return null;
        }
        $properties = get_object_vars($value);
        if ([] !== $properties && array_keys($properties) === range(0, \count($properties) - 1)) {
            return $path;
        }
        foreach ($properties as $key => $item) {
            $found = self::listShapedObjectIn($item, '' === $path ? (string) $key : \sprintf('%s.%s', $path, $key));
            if (null !== $found) {
                return $found;
            }
        }

        return null;
    }
}
