<?php

namespace App\Tests;

use App\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class LoginControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private string $email;
    private array $createdEmails = [];
    private const PASSWORD = 'ProjectFlow-test-2026!';

    protected function setUp(): void
    {
        $this->client = static::createClient([], ['HTTP_ORIGIN' => 'http://localhost']);
        $this->email = $this->newEmail();
        $em = static::getContainer()->get('doctrine.orm.entity_manager');
        $user = (new User())->setEmail($this->email)->setUsername('TestProjectFlow');
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $user->setPassword($hasher->hashPassword($user, self::PASSWORD));
        $em->persist($user);
        $em->flush();
    }

    protected function tearDown(): void
    {
        // Retirer uniquement les comptes générés par ce test, jamais les autres données.
        try {
            $connection = static::getContainer()->get('doctrine')->getConnection();
            foreach ($this->createdEmails as $email) {
                $connection->executeStatement('DELETE FROM "user" WHERE email = ?', [$email]);
            }
        } finally {
            parent::tearDown();
        }
    }

    private function newEmail(): string
    {
        return $this->createdEmails[] = 'auth-test-'.bin2hex(random_bytes(8)).'@example.test';
    }

    private function login(): void
    {
        $this->client->request('GET', '/login');
        $this->client->submitForm('Se connecter', [
            '_username' => $this->email,
            '_password' => self::PASSWORD,
        ]);
        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertSelectorTextContains('nav', 'Bonjour TestProjectFlow');
    }

    public function testRegistrationPersistsHashedPasswordAndLogsIn(): void
    {
        $email = $this->newEmail();
        $this->client->request('GET', '/register');
        self::assertSelectorExists('script[type="importmap"]');
        $this->client->submitForm('S’inscrire', [
            'registration_form[username]' => 'NouveauPseudo',
            'registration_form[email]' => $email,
            'registration_form[plainPassword]' => self::PASSWORD,
            'registration_form[agreeTerms]' => true,
        ]);
        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertSelectorTextContains('nav', 'Bonjour NouveauPseudo');
        self::assertSelectorNotExists('nav a[href="/register"]');
        $em = static::getContainer()->get('doctrine.orm.entity_manager');
        $em->clear();
        $user = $em->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertNotNull($user);
        self::assertSame('NouveauPseudo', $user->getUsername());
        self::assertNotSame(self::PASSWORD, $user->getPassword());
        self::assertTrue(static::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($user, self::PASSWORD));
        self::assertInstanceOf(\Doctrine\DBAL\Platforms\PostgreSQLPlatform::class, $em->getConnection()->getDatabasePlatform());
        $this->client->request('GET', '/register');
        self::assertResponseRedirects('/');
    }

    public function testInvalidCredentialsDoNotRevealAccountExistence(): void
    {
        foreach (['unknown-'.bin2hex(random_bytes(8)).'@example.test', $this->email] as $email) {
            $this->client->request('GET', '/login');
            $this->client->submitForm('Se connecter', ['_username' => $email, '_password' => 'incorrect']);
            self::assertResponseRedirects('/login');
            $this->client->followRedirect();
            self::assertSelectorTextContains('.alert-danger', 'Identifiants invalides.');
            self::assertSelectorNotExists('form[action="/logout"]');
        }
        $this->login();
        $this->client->request('GET', '/login');
        self::assertResponseRedirects('/');
    }

    public function testDuplicateEmail(): void
    {
        $this->client->request('GET', '/register');
        $this->client->submitForm('S’inscrire', [
            'registration_form[username]' => 'Doublon',
            'registration_form[email]' => $this->email,
            'registration_form[plainPassword]' => self::PASSWORD,
            'registration_form[agreeTerms]' => true,
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.invalid-feedback', 'Un compte utilise déjà cette adresse e-mail.');
        self::assertSame(1, static::getContainer()->get('doctrine.orm.entity_manager')->getRepository(User::class)->count(['email' => $this->email]));
    }

    public static function invalidRegistrationData(): iterable
    {
        yield 'pseudo vide' => ['username', '', 'Veuillez saisir votre pseudo.'];
        yield 'pseudo court' => ['username', 'ab', 'Le pseudo doit contenir au moins 3 caractères.'];
        yield 'pseudo long' => ['username', str_repeat('a', 51), 'Le pseudo ne doit pas dépasser 50 caractères.'];
        yield 'email invalide' => ['email', 'invalide', 'Veuillez saisir une adresse e-mail valide.'];
        yield 'mot de passe court' => ['plainPassword', 'abc', 'Le mot de passe doit contenir au moins 6 caractères.'];
        yield 'conditions refusées' => ['agreeTerms', false, 'Veuillez accepter les conditions d’utilisation.'];
    }

    #[DataProvider('invalidRegistrationData')]
    public function testInvalidRegistration(string $field, mixed $value, string $message): void
    {
        $email = $this->newEmail();
        $this->client->request('GET', '/register');
        $data = ['username' => 'TestValide', 'email' => $email, 'plainPassword' => self::PASSWORD, 'agreeTerms' => true];
        $data[$field] = $value;
        $parameters = [];
        foreach ($data as $key => $entry) {
            $parameters['registration_form['.$key.']'] = $entry;
        }
        $form = $this->client->getCrawler()->selectButton('S’inscrire')->form();
        // Désactiver les limites HTML pour vérifier la validation côté serveur.
        $form->disableValidation();
        $form->setValues($parameters);
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.invalid-feedback', $message);
        self::assertSelectorNotExists('form[action="/logout"]');
        self::assertSame(0, static::getContainer()->get('doctrine.orm.entity_manager')->getRepository(User::class)->count(['email' => $email]));
    }

    public function testLogoutRequiresPostAndCsrf(): void
    {
        $this->login();
        $this->client->request('GET', '/logout');
        self::assertResponseStatusCodeSame(405);
        $this->client->request('POST', '/logout', ['_csrf_token' => 'invalid']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/logout');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/');
        self::assertSelectorTextContains('nav', 'Bonjour TestProjectFlow');
        $this->client->submitForm('Se déconnecter', [], 'POST', ['HTTP_SEC_FETCH_SITE' => 'cross-site']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/');
        self::assertSelectorTextContains('nav', 'Bonjour TestProjectFlow');
        $this->client->submitForm('Se déconnecter');
        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertSelectorNotExists('form[action="/logout"]');
        self::assertSelectorExists('nav a[href="/login"]');
        self::assertSelectorExists('nav a[href="/register"]');
    }

    public function testCrossOriginLoginIsRejected(): void
    {
        $this->client->request('GET', '/login');
        $this->client->setServerParameter('HTTP_SEC_FETCH_SITE', 'cross-site');
        $this->client->setServerParameter('HTTP_ORIGIN', 'https://other.example');
        $this->client->submitForm('Se connecter', ['_username' => $this->email, '_password' => self::PASSWORD]);
        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-danger', 'Jeton CSRF invalide.');
    }
}
