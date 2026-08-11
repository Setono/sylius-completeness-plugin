<?php

declare(strict_types=1);

namespace Setono\SyliusCompletenessPlugin\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Sylius\Component\Core\Model\AdminUser;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * @group functional
 */
final class LintControllerTest extends WebTestCase
{
    private KernelBrowser $client;

    private EntityManagerInterface $entityManager;

    private AdminUser $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = self::createClient();

        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        $this->entityManager = $entityManager;

        $this->admin = new AdminUser();
        $this->admin->setUsername(uniqid('completeness_admin_', true));
        $this->admin->setEmail(uniqid('completeness_admin_', true) . '@example.com');
        $this->admin->setPlainPassword('password');
        $this->admin->setLocaleCode('en_US');
        $this->admin->setEnabled(true);

        $this->entityManager->persist($this->admin);
        $this->entityManager->flush();

        $this->client->loginUser(self::toSecurityUser($this->admin), 'admin');
    }

    protected function tearDown(): void
    {
        try {
            if ($this->entityManager->isOpen()) {
                $managed = $this->entityManager->find(AdminUser::class, $this->admin->getId());
                if (null !== $managed) {
                    $this->entityManager->remove($managed);
                    $this->entityManager->flush();
                }
            }
        } catch (\Throwable) {
            // best effort cleanup
        }

        parent::tearDown();
    }

    private static function toSecurityUser(object $user): UserInterface
    {
        if (!$user instanceof UserInterface) {
            throw new \LogicException('The admin user does not implement the Symfony security UserInterface');
        }

        return $user;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function lint(string $expression): array
    {
        $this->client->request('POST', '/admin/completeness/lint', ['expression' => $expression]);

        self::assertResponseIsSuccessful();

        $result = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($result);

        return $result;
    }

    /**
     * @test
     */
    public function it_accepts_a_valid_expression(): void
    {
        $result = $this->lint('word_count(product.getDescription()) >= 200');

        self::assertTrue($result['valid']);
        self::assertNull($result['error']);
        self::assertNull($result['position']);
    }

    /**
     * @test
     */
    public function it_treats_an_empty_expression_as_valid(): void
    {
        $result = $this->lint('   ');

        self::assertTrue($result['valid']);
    }

    /**
     * @test
     */
    public function it_reports_an_unknown_function(): void
    {
        $result = $this->lint('this_function_does_not_exist(product)');

        self::assertFalse($result['valid']);
        self::assertIsString($result['error']);
        self::assertStringContainsString('does not exist', $result['error']);
        // the raw ExpressionLanguage message repeats the expression; the endpoint must strip that tail
        self::assertStringNotContainsString('for expression', $result['error']);
        self::assertIsInt($result['position']);
    }

    /**
     * @test
     */
    public function it_reports_a_syntax_error(): void
    {
        $result = $this->lint('product.getName() >=');

        self::assertFalse($result['valid']);
        self::assertIsString($result['error']);
        self::assertIsInt($result['position']);
    }

    /**
     * @test
     */
    public function it_reports_an_unknown_variable(): void
    {
        $result = $this->lint('foo == "bar"');

        self::assertFalse($result['valid']);
        self::assertIsString($result['error']);
        self::assertStringContainsString('Variable "foo" is not valid', $result['error']);
    }
}
