<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Content\Application\Port\HomeStorefrontCache;
use App\Content\Domain\InvalidContent;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * The one way the controllers of Content ask and write. A value the domain refuses (a too long title, a link that is no
 * path, a photo that was not stored, a category that does not exist) becomes a 422 with a violation at that field, like
 * the violations of the body itself. A write of what the home page shows purges it once the write is committed; a
 * failure of Varnish does not undo the write (HomeStorefrontCache).
 */
final class ContentGateway
{
    use HandleTrait;

    public function __construct(
        #[Autowire(service: 'query.bus')] MessageBusInterface $queryBus,
        #[Autowire(service: 'command.bus')] private readonly MessageBusInterface $commandBus,
        private readonly HomeStorefrontCache $home,
    ) {
        $this->messageBus = $queryBus;
    }

    public function read(object $query): mixed
    {
        return $this->handle($query);
    }

    /**
     * @param bool $homeChanged the write changes what the home page shows: the page is purged
     *
     * @throws UnprocessableEntityHttpException the domain refused a value of the body
     */
    public function write(object $command, object $body, bool $homeChanged): void
    {
        try {
            $this->commandBus->dispatch($command);
        } catch (\Throwable $cause) {
            if (!$cause instanceof InvalidContent) {
                throw $cause;
            }

            throw new UnprocessableEntityHttpException(previous: new ValidationFailedException($body, new ConstraintViolationList([new ConstraintViolation($cause->getMessage(), null, [], $body, $cause->field, null)])));
        }
        if ($homeChanged) {
            $this->home->homeChanged();
        }
    }
}
