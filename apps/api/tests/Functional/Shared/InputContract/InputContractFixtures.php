<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared\InputContract;

use App\Backoffice\Application\Access\AccessActor;
use App\Backoffice\Application\Access\AddRoleMember;
use App\Backoffice\Application\Access\CreateRole;
use App\Backoffice\Application\Staff\StaffAccount;
use App\Catalog\Application\Search\ProductIndexing;
use App\Catalog\Application\Search\ReindexOutcome;
use App\Catalog\Domain\Category\Category;
use App\Catalog\Domain\Product\ProductStatus;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRedirectRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineProductRepository;
use App\Catalog\Infrastructure\Search\ElasticsearchClientFactory;
use App\Catalog\Infrastructure\SystemClock;
use App\Customer\Application\Command\AddAddress;
use App\Customer\Application\Command\AddressFields;
use App\Customer\Application\Query\AddressView;
use App\Invoicing\Application\Command\IssueInvoiceForOrder;
use App\Ordering\Application\CartReference;
use App\Ordering\Application\Command\ChangeOrderStatus;
use App\Ordering\Application\Command\MarkOrderPaid;
use App\Ordering\Application\Command\PlacedOrder;
use App\Ordering\Application\Command\PlaceOrder;
use App\Ordering\Application\Command\ReturnLine;
use App\Ordering\Application\Command\SubmitReturnRequest;
use App\Ordering\Application\Command\SubmittedReturnRequest;
use App\Ordering\Application\OrderAccess;
use App\Ordering\Domain\StaffTransition;
use App\Pricing\Domain\Combination\Combinations;
use App\Pricing\Domain\Combination\DiscountType;
use App\Pricing\Domain\Price\VariantId;
use App\Pricing\Domain\Promotion\PercentOff;
use App\Pricing\Domain\Promotion\Promotion;
use App\Pricing\Domain\Promotion\PromotionBenefit;
use App\Pricing\Domain\Promotion\PromotionId;
use App\Pricing\Domain\Promotion\PromotionType;
use App\Pricing\Infrastructure\Persistence\Doctrine\DoctrineDiscountCodeRepository;
use App\Pricing\Infrastructure\Persistence\Doctrine\DoctrinePromotionRepository;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\DiscountCodeFactory;
use App\Tests\Factory\ProductFactory;
use App\Tests\Integration\Cart\CartFixture;
use App\Tests\Integration\Invoicing\InvoicingFixture;
use App\Tests\Integration\Ordering\OrderingFixture;
use App\Tests\Integration\Payment\StoredPaymentFixture;
use App\Tests\Support\InMemory\InMemoryStaffDirectory;
use App\Tests\Support\OriginalImages;
use App\Tests\Support\PickingPlans;
use App\Tests\Support\Security\TestTokenFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Uid\Uuid;

/**
 * The named states the rows of the input contract start from, built with the factories and fixtures of the modules
 * on shop_test inside the transaction of the test, so every test builds its own from nothing. A fixture gives the
 * values of the placeholders of its rows.
 */
final readonly class InputContractFixtures
{
    public const string NONE = 'none';

    /** The original of the image the product writes of the rows name: the fixtures put it in the test bucket. */
    private const string IMAGE_KEY = 'originals/0c0e7a0c0e7a0c0e7a0c0e7a0c0e7a0c0e7a0c0e7a0c0e7a0c0e7a0c0e7a0c0e.jpg';
    /** The one product the fixture `indexedProduct` writes to the index of the tests, so the index keeps one copy. */
    private const string INDEXED_PRODUCT = '0193a0c4-7c1a-7c4e-9a6e-3f1d2b4c5a61';

    /**
     * @param ContainerInterface|null $container the container of the test, for the fixtures that write to the image
     *                                           storage or to the search index
     */
    public function __construct(private EntityManagerInterface $entityManager, private ?ContainerInterface $container = null)
    {
    }

    /**
     * @return array<string, string> the value of each placeholder, by its name
     */
    public function build(string $fixture): array
    {
        return match ($fixture) {
            self::NONE => [],
            'product' => $this->product(),
            'productById' => ['id' => $this->product()['productId']],
            'productWrite' => $this->productWrite(),
            'productEdit' => $this->productEdit(),
            'indexedProduct' => $this->indexedProduct(),
            'variant' => $this->variant(),
            // A warehouse at version 1 besides the main one.
            'warehouse' => ['id' => $this->warehouse()],
            // A variant with 5 units in the main warehouse and another warehouse to move them to.
            'transfer' => [...$this->variant(), 'warehouseId' => $this->warehouse()],
            'category' => ['id' => $this->category()->id()->toString()],
            'categoryRedirect' => ['path' => $this->categoryRedirect()],
            'guestCart' => ['cartId' => CartFixture::cart($this->entityManager->getConnection())],
            'deliveryMethod' => ['id' => OrderingFixture::freeDeliveryMethod($this->entityManager->getConnection())],
            'newDeliveryMethod' => ['id' => $this->deliveryMethod()],
            'contentImage' => $this->contentImage(),
            'contentBanner' => $this->contentBanner(),
            'contentSection' => ['id' => $this->contentSection()],
            'contentPage' => ['slug' => $this->contentPage()],
            'discountCode' => $this->discountCode(),
            'promotion' => $this->promotion(),
            'guestCheckout' => $this->checkout(null),
            'customerCheckout' => $this->checkout(TestTokenFactory::CUSTOMER_ID),
            'guestOrder' => $this->guestOrder(),
            'customerAddress' => ['addressId' => $this->customerAddress()],
            'customerOrder' => ['orderId' => OrderingFixture::order($this->entityManager->getConnection(), customerId: TestTokenFactory::CUSTOMER_ID)],
            'paidOrder' => $this->paidOrderToShip(),
            'cancelledOrder' => ['orderId' => $this->cancelledOrder()],
            'shippedOrder' => ['orderId' => $this->shippedOrder()],
            'returnedOrder' => $this->returnedOrder(),
            'deliveredGuestOrder' => $this->deliveredOrder(null),
            'deliveredCustomerOrder' => $this->deliveredOrder(TestTokenFactory::CUSTOMER_ID),
            'returnRequest' => $this->returnRequest(),
            'searchedOrder' => $this->searchedOrder(),
            'invoice' => $this->invoice(),
            'searchedCustomer' => $this->searchedCustomer(),
            'staffDirectory' => $this->staffDirectory(),
            'searchedStaff' => $this->searchedStaff(),
            'staffAccount' => ['id' => $this->searchedStaff()['staffId']],
            'role' => $this->role(),
            'roleWithMember' => $this->roleWithMember(),
            // A payment of an unknown order paid twice: its refund is to do.
            'paymentToRefund' => ['paymentId' => StoredPaymentFixture::payment($this->entityManager->getConnection(), Uuid::v7()->toRfc4122(), refund: ['duplicate', '2026-11-05 12:20:00+00:00'])],
            default => throw new \LogicException(\sprintf('No fixture "%s".', $fixture)),
        };
    }

    /**
     * A published Catalog product with one variant in a new category.
     *
     * @return array{productId: string, categoryId: string}
     */
    private function product(): array
    {
        $category = $this->category();
        $product = ProductFactory::createOne(['mainCategory' => $category]);
        new DoctrineProductRepository($this->entityManager)->save($product, null, null, new \DateTimeImmutable());

        return ['productId' => $product->id()->toString(), 'categoryId' => $category->id()->toString()];
    }

    /**
     * What a product is created from: a new category and an original in the image storage.
     *
     * @return array{categoryId: string, imageKey: string}
     */
    private function productWrite(): array
    {
        OriginalImages::exist($this->container(), self::IMAGE_KEY);

        return ['categoryId' => $this->category()->id()->toString(), 'imageKey' => self::IMAGE_KEY];
    }

    /**
     * A draft product (never published, so the values of its variants may change) at version 1 named „Buty biegowe”,
     * along the axis Rozmiar with the variants M and L, and the original of productWrite() it is
     * changed to.
     *
     * @return array{id: string, categoryId: string, imageKey: string, variantM: string, variantL: string}
     */
    private function productEdit(): array
    {
        OriginalImages::exist($this->container(), self::IMAGE_KEY);
        $category = $this->category();
        $variantM = Uuid::v7()->toRfc4122();
        $variantL = Uuid::v7()->toRfc4122();
        $product = ProductFactory::createOne([
            'name' => 'Buty biegowe',
            'mainCategory' => $category,
            'variantAxes' => ['Rozmiar'],
            'variants' => [['id' => $variantM, 'values' => ['M']], ['id' => $variantL, 'values' => ['L']]],
            'status' => ProductStatus::Draft,
        ]);
        new DoctrineProductRepository($this->entityManager)->save($product, null, null, new \DateTimeImmutable());

        return [
            'id' => $product->id()->toString(),
            'categoryId' => $category->id()->toString(),
            'imageKey' => self::IMAGE_KEY,
            'variantM' => $variantM,
            'variantL' => $variantL,
        ];
    }

    /**
     * A published product named „Namiot Zefir” the lists of products find, also the list of the store: it is written
     * to the index of the tests by the indexing of the application. Its id is always the same, so every build replaces
     * the one document instead of leaving another one in the index after the rollback of the database.
     *
     * @return array{productId: string, productName: string, categoryId: string}
     */
    private function indexedProduct(): array
    {
        $name = 'Namiot Zefir';
        $category = $this->category();
        $product = ProductFactory::createOne(['id' => self::INDEXED_PRODUCT, 'name' => $name, 'mainCategory' => $category]);
        new DoctrineProductRepository($this->entityManager)->save($product, null, null, new \DateTimeImmutable());

        $container = $this->container();
        $indexing = $container->get(ProductIndexing::class);
        \assert($indexing instanceof ProductIndexing);
        if (ReindexOutcome::Indexed !== $indexing->reindex(self::INDEXED_PRODUCT)) {
            throw new \LogicException('The product of the fixture indexedProduct is not in the index.');
        }
        $clients = $container->get('test.'.ElasticsearchClientFactory::class);
        \assert($clients instanceof ElasticsearchClientFactory);
        $alias = $container->getParameter('app.search.alias');
        \assert(\is_string($alias));
        $clients->create(5.0)->indices()->refresh(['index' => $alias]);

        return ['productId' => self::INDEXED_PRODUCT, 'productName' => $name, 'categoryId' => $category->id()->toString()];
    }

    private function container(): ContainerInterface
    {
        return $this->container ?? throw new \LogicException('This fixture needs the container of the test.');
    }

    /**
     * The default variant of a new product with a current price and a stock.
     *
     * @return array{variantId: string, productId: string}
     */
    private function variant(): array
    {
        [$variantId, $productId] = OrderingFixture::variant($this->entityManager->getConnection(), 1000, 5);

        return ['variantId' => $variantId, 'productId' => $productId];
    }

    private function warehouse(): string
    {
        $id = Uuid::v7()->toRfc4122();
        $this->entityManager->getConnection()->executeStatement(
            "INSERT INTO inventory_warehouse (id, code, name, priority, version) VALUES (?, 'T-WAW', 'Magazyn testowy', 2, 1)",
            [$id],
        );

        return $id;
    }

    /**
     * A new empty root category, at version 1.
     */
    private function category(): Category
    {
        $category = CategoryFactory::createOne();
        new DoctrineCategoryRepository($this->entityManager, new SystemClock())->save($category);

        return $category;
    }

    /**
     * An old address that leads to a new category.
     */
    private function categoryRedirect(): string
    {
        $category = $this->category();
        $path = 'stary-'.$category->slug()->value();
        new DoctrineCategoryRedirectRepository($this->entityManager)->record([$path => $category->id()]);

        return $path;
    }

    /**
     * A new active delivery method at version 1, named „Kurier do zmiany”.
     */
    private function deliveryMethod(): string
    {
        $id = Uuid::v7()->toRfc4122();
        $this->entityManager->getConnection()->executeStatement(
            "INSERT INTO delivery_method (id, name, description, price_gross, free_from_gross, active, position, tracking_url_template, created_at, updated_at, version)
             VALUES (?, 'Kurier do zmiany', '', 1500, NULL, true, 20, NULL, now(), now(), 1)",
            [$id],
        );

        return $id;
    }

    /**
     * The original a banner is made from, in the image storage.
     *
     * @return array{imageKey: string}
     */
    private function contentImage(): array
    {
        OriginalImages::exist($this->container(), self::IMAGE_KEY);

        return ['imageKey' => self::IMAGE_KEY];
    }

    /**
     * An active banner at version 1 titled „Baner do zmiany”, with the original of contentImage().
     *
     * @return array{id: string, imageKey: string}
     */
    private function contentBanner(): array
    {
        $image = $this->contentImage();
        $id = Uuid::v7()->toRfc4122();
        $this->entityManager->getConnection()->executeStatement(
            "INSERT INTO content_banner (id, position, image_key, image_alt, eyebrow, title, text, link_path, link_label, active, visible_from, visible_until, created_at, updated_at, version)
             VALUES (?, 1, ?, 'Zdjęcie', NULL, 'Baner do zmiany', NULL, NULL, NULL, true, NULL, NULL, now(), now(), 1)",
            [$id, $image['imageKey']],
        );

        return ['id' => $id, 'imageKey' => $image['imageKey']];
    }

    /**
     * An active section of new products at version 1 titled „Sekcja do zmiany”.
     */
    private function contentSection(): string
    {
        $id = Uuid::v7()->toRfc4122();
        $this->entityManager->getConnection()->executeStatement(
            "INSERT INTO content_home_section (id, kind, title, category_id, position, active, created_at, updated_at, version)
             VALUES (?, 'new', 'Sekcja do zmiany', NULL, 1, true, now(), now(), 1)",
            [$id],
        );

        return $id;
    }

    /**
     * The information page „kontakt” at version 1 with one section.
     */
    private function contentPage(): string
    {
        $this->entityManager->getConnection()->executeStatement(
            "INSERT INTO content_page (slug, title, lead, sections, updated_at, version)
             VALUES ('kontakt', 'Kontakt', 'Zapowiedź', '[{\"heading\":\"Adres\",\"body\":\"ul. Przykładowa 1\"}]', now(), 1)
             ON CONFLICT (slug) DO NOTHING",
        );

        return 'kontakt';
    }

    /**
     * An enabled discount code with a text of its own: the beginning of it is what the list of codes finds it by.
     *
     * @return array{id: string, code: string}
     */
    private function discountCode(): array
    {
        $code = DiscountCodeFactory::createOne();
        new DoctrineDiscountCodeRepository($this->entityManager)->save($code);

        return ['id' => $code->id()->toString(), 'code' => $code->code()->toString()];
    }

    /**
     * A planned promotion of a variant with a price, at version 1, named „Jesień”.
     *
     * @return array{id: string, variantId: string, name: string}
     */
    private function promotion(): array
    {
        [$variantId] = OrderingFixture::variant($this->entityManager->getConnection(), 1000, 5);
        $id = Uuid::v7()->toRfc4122();
        $now = new \DateTimeImmutable();
        new DoctrinePromotionRepository($this->entityManager)->save(Promotion::plan(
            PromotionId::fromString($id),
            PromotionType::Catalog,
            'Jesień',
            PromotionBenefit::percent(PercentOff::of(20)),
            $now->modify('+1 day'),
            $now->modify('+5 days'),
            [VariantId::fromString($variantId)],
            null,
            null,
            Combinations::defaultsFor(DiscountType::Catalog),
            null,
            $now,
        ));
        $this->entityManager->clear();

        return ['id' => $id, 'variantId' => $variantId, 'name' => 'Jesień'];
    }

    /**
     * An open cart of a guest (null) or of the customer of TestTokenFactory with one unit of a variant of 12,30 zł,
     * and the free delivery method: what an order is placed from, for 12,30 zł.
     *
     * @return array{cartId: string, deliveryMethodId: string, variantId: string}
     */
    private function checkout(?string $customerId): array
    {
        $connection = $this->entityManager->getConnection();
        [$variantId] = OrderingFixture::variant($connection, 1000, 5);

        return [
            'cartId' => CartFixture::cart($connection, customerId: $customerId, lines: [[$variantId, 1]]),
            'deliveryMethodId' => OrderingFixture::freeDeliveryMethod($connection),
            'variantId' => $variantId,
        ];
    }

    /**
     * An order of a guest placed through the command of the checkout (one unit of 12,30 zł) and paid: version 2, with its
     * reservation and history, what a staff member changes.
     */
    private function paidOrder(): string
    {
        ['cartId' => $cartId, 'deliveryMethodId' => $deliveryMethodId, 'variantId' => $variantId] = $this->checkout(null);
        $placed = $this->dispatch(new PlaceOrder(CartReference::guest($cartId), 'jan@example.com', 'Jan Kowalski', '600100200', 'Długa 1', '00-950', 'Warszawa',
            $deliveryMethodId, 1230, [['variantId' => $variantId, 'quantity' => 1]], 'fixture-'.$cartId));
        \assert($placed instanceof PlacedOrder);
        $this->dispatch(new MarkOrderPaid($placed->order->orderId, Uuid::v7()->toRfc4122(), 1230, 'PLN', new \DateTimeImmutable()));
        $this->entityManager->clear();

        return $placed->order->orderId;
    }

    /**
     * A paid order and the variant of its one unit, which waits in the main warehouse: what the picking plan of a
     * shipment names (docs/features/warehouses/spec.md, R6).
     *
     * @return array{orderId: string, variantId: string}
     */
    private function paidOrderToShip(): array
    {
        $orderId = $this->paidOrder();
        [$picked] = PickingPlans::of($this->container(), $orderId);

        return ['orderId' => $orderId, 'variantId' => $picked->variantId];
    }

    /**
     * A paid order cancelled by a staff member, with its refund pending (version 3).
     */
    private function cancelledOrder(): string
    {
        $orderId = $this->paidOrder();
        $this->dispatch(new ChangeOrderStatus($orderId, StaffTransition::Cancel, 2, 'Brak towaru', 'kc-staff-1', 'anna'));
        $this->entityManager->clear();

        return $orderId;
    }

    /**
     * A paid order shipped by a staff member (version 3), the state a return is registered from.
     */
    private function shippedOrder(): string
    {
        $orderId = $this->paidOrder();
        $this->dispatch(new ChangeOrderStatus($orderId, StaffTransition::Ship, 2, null, 'kc-staff-1', 'anna', null, PickingPlans::of($this->container(), $orderId)));
        $this->entityManager->clear();

        return $orderId;
    }

    /**
     * A shipped order returned by a staff member (version 4) and its return, the goods waiting to be restocked and the
     * refund to be made.
     *
     * @return array{orderId: string, returnId: string}
     */
    private function returnedOrder(): array
    {
        $orderId = $this->shippedOrder();
        $this->dispatch(new ChangeOrderStatus($orderId, StaffTransition::Return, 3, 'Paczka wróciła', 'kc-staff-1', 'anna'));
        $this->entityManager->clear();
        $returnId = $this->entityManager->getConnection()->fetchOne('SELECT id FROM ordering_order_return WHERE order_id = ?', [$orderId]);
        \assert(\is_string($returnId));

        return ['orderId' => $orderId, 'returnId' => $returnId];
    }

    /**
     * An order of a guest, or of the customer of the tokens, placed through the checkout (one unit of 12,30 zł), paid,
     * shipped and delivered now (version 4): the order a return or complaint request is submitted for, and of the
     * customer the product they may review. The access token is the one of the guest, empty for the customer.
     *
     * @return array{orderId: string, accessToken: string, variantId: string, productId: string}
     */
    private function deliveredOrder(?string $customerId): array
    {
        ['cartId' => $cartId, 'deliveryMethodId' => $deliveryMethodId, 'variantId' => $variantId] = $this->checkout($customerId);
        $cart = null === $customerId ? CartReference::guest($cartId) : CartReference::customer($customerId);
        $placed = $this->dispatch(new PlaceOrder($cart, 'jan@example.com', 'Jan Kowalski', '600100200', 'Długa 1', '00-950', 'Warszawa',
            $deliveryMethodId, 1230, [['variantId' => $variantId, 'quantity' => 1]], 'fixture-'.$cartId));
        \assert($placed instanceof PlacedOrder);
        $orderId = $placed->order->orderId;
        $this->dispatch(new MarkOrderPaid($orderId, Uuid::v7()->toRfc4122(), 1230, 'PLN', new \DateTimeImmutable()));
        $this->entityManager->clear();
        $this->dispatch(new ChangeOrderStatus($orderId, StaffTransition::Ship, 2, null, 'kc-staff-1', 'anna', null, PickingPlans::of($this->container(), $orderId)));
        $this->dispatch(new ChangeOrderStatus($orderId, StaffTransition::Deliver, 3, null, 'kc-staff-1', 'anna'));
        $this->entityManager->clear();
        $accessToken = $this->entityManager->getConnection()->fetchOne('SELECT access_token FROM ordering_order WHERE id = ?', [$orderId]);
        $productId = $this->entityManager->getConnection()->fetchOne('SELECT product_id FROM ordering_order_line WHERE order_id = ?', [$orderId]);

        return ['orderId' => $orderId, 'accessToken' => \is_string($accessToken) ? $accessToken : '', 'variantId' => $variantId, 'productId' => \is_string($productId) ? $productId : ''];
    }

    /**
     * A return request of a guest for the one unit of a delivered order, waiting for the decision of the staff
     * (version 1).
     *
     * @return array{requestId: string, variantId: string}
     */
    private function returnRequest(): array
    {
        ['orderId' => $orderId, 'accessToken' => $accessToken, 'variantId' => $variantId] = $this->deliveredOrder(null);
        $submitted = $this->dispatch(new SubmitReturnRequest($orderId, OrderAccess::guest($accessToken), Uuid::v4()->toRfc4122(), 'withdrawal', null, null, [new ReturnLine($variantId, 1)]));
        \assert($submitted instanceof SubmittedReturnRequest);
        $this->entityManager->clear();

        return ['requestId' => $submitted->request->id, 'variantId' => $variantId];
    }

    /**
     * An order of a guest whose full name no other order of the tests has, what the search of the order list finds.
     *
     * @return array{orderId: string, orderName: string}
     */
    private function searchedOrder(): array
    {
        $name = 'Zenobia Wierzbięta';

        return ['orderId' => OrderingFixture::order($this->entityManager->getConnection(), email: 'zenobia@example.com', fullName: $name), 'orderName' => $name];
    }

    /**
     * A customer with an order and its row of the customer list, under a name no other customer of the tests has.
     *
     * @return array{customerId: string, customerName: string}
     */
    private function searchedCustomer(): array
    {
        $connection = $this->entityManager->getConnection();
        $customerId = 'kc-text-'.Uuid::v7()->toRfc4122();
        $name = 'Bogumiła Szczęsna';
        $orderId = OrderingFixture::order($connection, email: 'bogumila@example.com', customerId: $customerId, fullName: $name);
        $connection->executeStatement(
            "INSERT INTO ordering_customer (customer_id, email, full_name, phone, order_count, paid_count, paid_gross, first_order_at, last_order_at, last_order_id)
             VALUES (?, 'bogumila@example.com', ?, '+48600100200', 1, 0, 0, now(), now(), ?)",
            [$customerId, $name, $orderId],
        );

        return ['customerId' => $customerId, 'customerName' => $name];
    }

    /**
     * The invoice of a shipped order of a person (version 1), what the panel corrects the buyer of.
     *
     * @return array{invoiceId: string, orderId: string}
     */
    private function invoice(): array
    {
        $connection = $this->entityManager->getConnection();
        $orderId = InvoicingFixture::shippedOrder($connection);
        $this->dispatch(new IssueInvoiceForOrder($orderId));
        $invoiceId = InvoicingFixture::invoices($connection, $orderId)[0]['id'];
        \assert(\is_string($invoiceId));
        $this->entityManager->clear();

        return ['invoiceId' => $invoiceId, 'orderId' => $orderId];
    }

    /**
     * The staff accounts of the in-memory Keycloak of the tests, emptied and answering.
     *
     * @return array<string, string>
     */
    private function staffDirectory(): array
    {
        $directory = $this->container()->get(InMemoryStaffDirectory::class);
        \assert($directory instanceof InMemoryStaffDirectory);
        $directory->reset();

        return [];
    }

    /**
     * A staff account of the in-memory Keycloak under a name no other account has, what the search of the staff list finds.
     *
     * @return array{staffId: string, staffName: string}
     */
    private function searchedStaff(): array
    {
        $this->staffDirectory();
        $directory = $this->container()->get(InMemoryStaffDirectory::class);
        \assert($directory instanceof InMemoryStaffDirectory);
        $id = Uuid::v4()->toRfc4122();
        $directory->add(new StaffAccount($id, 'zenobia.w', 'Zenobia', 'Wierzbięta', 'zenobia@example.com', true, false, false, false, false));

        return ['staffId' => $id, 'staffName' => 'Wierzbięta'];
    }

    /**
     * A new role without members, in the version the first change is based on.
     *
     * @return array{id: string, version: string}
     */
    private function role(): array
    {
        $id = Uuid::v7()->toRfc4122();
        $this->dispatch(new CreateRole($id, $this->superAdmin(), 'Obsługa '.substr($id, -12), 'Zamówienia i zwroty.', ['orders.view']));
        $version = $this->entityManager->getConnection()->fetchOne('SELECT version FROM backoffice_role WHERE id = :id', ['id' => $id]);
        \assert(is_numeric($version));

        return ['id' => $id, 'version' => (string) $version];
    }

    /**
     * A new role with one member, a staff account of the in-memory Keycloak under a name no other account has.
     *
     * @return array{id: string, staffId: string, staffName: string}
     */
    private function roleWithMember(): array
    {
        $staff = $this->searchedStaff();
        $role = $this->role();
        $this->dispatch(new AddRoleMember($role['id'], $staff['staffId'], $this->superAdmin()));

        return ['id' => $role['id'], ...$staff];
    }

    private function superAdmin(): AccessActor
    {
        return new AccessActor(TestTokenFactory::STAFF_ID, 'Administrator', true, []);
    }

    /**
     * The id of a saved address of the customer of the test token.
     */
    private function customerAddress(): string
    {
        $book = $this->dispatch(new AddAddress(TestTokenFactory::CUSTOMER_ID, new AddressFields('Jan Kowalski', '600100200', 'ul. Długa 5/3', '00-950', 'Warszawa')));
        \assert(\is_array($book) && isset($book[0]) && $book[0] instanceof AddressView);

        return $book[0]->id;
    }

    private function dispatch(object $command): mixed
    {
        $bus = $this->container()->get('command.bus');
        \assert($bus instanceof MessageBusInterface);

        return $bus->dispatch($command)->last(HandledStamp::class)?->getResult();
    }

    /**
     * A new order of a guest and the access token it is reached with.
     *
     * @return array{orderId: string, accessToken: string}
     */
    private function guestOrder(): array
    {
        $connection = $this->entityManager->getConnection();
        $orderId = OrderingFixture::order($connection);
        $accessToken = $connection->fetchOne('SELECT access_token FROM ordering_order WHERE id = ?', [$orderId]);
        \assert(\is_string($accessToken));

        return ['orderId' => $orderId, 'accessToken' => $accessToken];
    }
}
