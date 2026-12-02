<?php

declare(strict_types=1);

namespace Drupal\Tests\soda_scs_manager\Kernel\Form;

use Drupal\Core\Form\FormState;
use Drupal\soda_scs_manager\Traits\SodaScsProjectMemberInvitationTrait;
use Drupal\Tests\soda_scs_manager\Kernel\SodaScsKernelTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Invitations of people whose registration is approved but who never logged in.
 *
 * Issue 3643141: approval creates the Keycloak user only; the Drupal account
 * appears on the first login. The form must say so instead of "not found".
 */
#[Group('soda_scs_manager')]
class SodaScsInvitationApprovedRegistrationTest extends SodaScsKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function installSchemas(): void {
    $this->installSchema('system', ['sequences']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('soda_scs_manager', ['keycloak_user_registration']);
    $this->installEntitySchema('user');
  }

  /**
   * An approved registration without account gets the "log in first" text.
   */
  public function testApprovedRegistrationWithoutAccountIsExplained(): void {
    $this->insertRegistration('newcomer', 'newcomer@example.test', 'approved');

    $errors = $this->validate('newcomer@example.test');

    $this->assertCount(1, $errors);
    $this->assertStringContainsString('has been approved but has not logged in yet', (string) reset($errors));
  }

  /**
   * A pending registration and an unknown name stay "could not be found".
   */
  public function testPendingOrUnknownIsNotFound(): void {
    $this->insertRegistration('waiting', 'waiting@example.test', 'pending');

    foreach (['waiting', 'nobody'] as $identifier) {
      $errors = $this->validate($identifier);
      $this->assertStringContainsString('could not be found', (string) reset($errors), $identifier);
    }
  }

  /**
   * Validates one invitation line and returns the form errors.
   *
   * @return array<string, \Drupal\Core\StringTranslation\TranslatableMarkup|string>
   *   The errors.
   */
  private function validate(string $identifier): array {
    $formState = new FormState();
    $formState->setValue('memberInvitations', $identifier);
    (new InvitationValidationProbe($this->container->get('entity_type.manager')))->validate($formState);
    return $formState->getErrors();
  }

  /**
   * Stores a self-registration.
   */
  private function insertRegistration(string $username, string $email, string $status): void {
    $this->container->get('database')->insert('keycloak_user_registration')->fields([
      'email' => $email,
      'username' => $username,
      'first_name' => 'Test',
      'last_name' => 'Person',
      'interface_langcode' => 'en',
      'timezone' => 'UTC',
      'password' => '',
      'status' => $status,
      'created' => time(),
      'updated' => time(),
    ])->execute();
  }

}

/**
 * Uses the invitation trait outside a form.
 */
class InvitationValidationProbe {

  use SodaScsProjectMemberInvitationTrait;

  public function __construct(protected $entityTypeManager) {}

  /**
   * Runs the trait's validation.
   */
  public function validate(FormState $formState): void {
    $this->validateMemberInvitations($formState);
  }

  /**
   * Returns the string untranslated, with placeholders replaced.
   */
  protected function t(string $string, array $args = []): string {
    return strtr($string, $args);
  }

}
