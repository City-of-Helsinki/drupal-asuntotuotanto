<?php

declare(strict_types=1);

namespace Drupal\Tests\asu_rest\Unit;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\simple_oauth\Entities\AccessTokenEntity;
use Drupal\Tests\UnitTestCase;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Validator;
use League\OAuth2\Server\CryptKey;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\Traits\ClientTrait;
use League\OAuth2\Server\Entities\Traits\EntityTrait;

/**
 * Tests simple_oauth 5.x token signing against lcobucci/jwt 5.
 *
 * @group asu_rest
 */
final class SimpleOauthJwtCompatibilityTest extends UnitTestCase {

  /**
   * Temporary private key file path.
   */
  private string $keyPath;

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if (isset($this->keyPath) && is_file($this->keyPath)) {
      unlink($this->keyPath);
    }
    parent::tearDown();
  }

  /**
   * Signed token verifies and keeps claims added by the alter hook.
   */
  public function testConvertToJwtSignsTokenAndKeepsPrivateClaims(): void {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $private_pem);
    $public_pem = openssl_pkey_get_details($key)['key'];
    $this->keyPath = tempnam(sys_get_temp_dir(), 'asu_jwt_');
    file_put_contents($this->keyPath, $private_pem);

    $module_handler = $this->createMock(ModuleHandlerInterface::class);
    $module_handler->method('alter')
      ->willReturnCallback(static function (string $hook, array &$claims): void {
        $claims['asu_claim'] = 'kept';
      });
    $time = $this->createMock(TimeInterface::class);
    $time->method('getCurrentTime')->willReturn(time());
    $container = new ContainerBuilder();
    $container->set('module_handler', $module_handler);
    $container->set('datetime.time', $time);
    \Drupal::setContainer($container);

    $client = new class() implements ClientEntityInterface {
      use ClientTrait;
      use EntityTrait;
    };
    $client->setIdentifier('example_client');

    $entity = new AccessTokenEntity();
    $entity->setIdentifier('example_token_id');
    $entity->setClient($client);
    $entity->setUserIdentifier('1');
    $entity->setExpiryDateTime(new \DateTimeImmutable('+1 hour'));
    $entity->setPrivateKey(new CryptKey($this->keyPath, NULL, FALSE));

    $token = (new Parser(new JoseEncoder()))->parse($entity->convertToJWT()->toString());

    $this->assertTrue((new Validator())->validate($token, new SignedWith(new Sha256(), InMemory::plainText($public_pem))));
    $this->assertSame('kept', $token->claims()->get('asu_claim'));
    $this->assertSame(['example_client'], $token->claims()->get('aud'));
    $this->assertSame('1', $token->claims()->get('sub'));
  }

}
