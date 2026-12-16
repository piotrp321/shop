<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Audit;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Shared\Application\Audit\AuditActor;
use App\Shared\Infrastructure\Http\ClientIp;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Gives the audit trail the context of a write of the panel API and checks it was audited
 * (docs/features/audit-log/spec.md, "Jeden mechanizm"). After the access check of the route passed, it keeps the staff
 * member, the permission of the route (#[IsGranted] with a key of PermissionCatalog), the route and the client address.
 * A successful write that wrote no entry and is not on the list UNAUDITED fails in `test` and `dev` (so the functional
 * test of every route guards the coverage) and is an error log in `prod` (Sentry).
 */
final readonly class AuditRequestSubscriber implements EventSubscriberInterface
{
    /**
     * The writes of the panel without an entry, with the reason (docs/features/audit-log/spec.md, "Zakres audytu (D1)").
     * AuditTrailEndpointTest compares the list with the router.
     */
    public const array UNAUDITED = [
        'backoffice_import_parts' => 'technical: signed addresses of the parts of an upload; the upload is audited when it is created, completed or cancelled',
        'ordering_backoffice_return_quote' => 'read: computes a quote of a return without saving anything',
        'catalog_upload_product_image' => 'technical: stores an image object; the product records it when it is saved',
        'backoffice_upload_avatar' => 'preference of the staff member: their own picture',
        'backoffice_remove_avatar' => 'preference of the staff member: their own picture',
        'backoffice_notifications_read_all' => 'preference of the staff member: marks their own notifications read',
    ];

    private const string ADMIN_PATH = '/api/v1/admin/';

    public function __construct(
        private AuditContext $context,
        private Security $security,
        private ClientIp $clientIp,
        private LoggerInterface $logger,
        #[Autowire('%kernel.environment%')] private string $environment,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // After IsGrantedAttributeListener (priority 20): only a request that passed the access check gets a context.
            KernelEvents::CONTROLLER_ARGUMENTS => ['onControllerArguments', 10],
            KernelEvents::RESPONSE => ['onResponse', 0],
        ];
    }

    public function onControllerArguments(ControllerArgumentsEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !self::isPanelWrite($request)) {
            return;
        }
        $member = $this->security->getUser();
        if (!$member instanceof AuthenticatedStaffMember) {
            return;
        }
        $permission = null;
        foreach ($event->getAttributes(IsGranted::class) as $attribute) {
            if (\is_string($attribute->attribute) && PermissionCatalog::has($attribute->attribute)) {
                $permission = $attribute->attribute;
            }
        }
        $this->context->start(
            AuditActor::staff($member->id(), $member->name() ?? $member->username(), $member->isSuperAdmin()),
            $permission,
            self::route($request),
            $this->clientIp->address($request),
        );
    }

    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !self::isPanelWrite($request) || !$event->getResponse()->isSuccessful() || null === $this->context->actor()) {
            return;
        }
        $route = self::route($request);
        if ($this->context->entries() > 0 || \array_key_exists($route, self::UNAUDITED)) {
            return;
        }
        if ('prod' !== $this->environment) {
            throw new \LogicException(\sprintf('The write %s of the panel wrote no audit entry (docs/features/audit-log/spec.md).', $route));
        }
        $this->logger->error('audit_entry_missing', ['route' => $route]);
    }

    private static function route(Request $request): string
    {
        $route = $request->attributes->get('_route');

        return \is_string($route) ? $route : '';
    }

    private static function isPanelWrite(Request $request): bool
    {
        return !\in_array($request->getMethod(), [Request::METHOD_GET, Request::METHOD_HEAD, Request::METHOD_OPTIONS], true)
            && str_starts_with($request->getPathInfo(), self::ADMIN_PATH);
    }
}
