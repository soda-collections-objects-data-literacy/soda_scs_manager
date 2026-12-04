<?php

declare(strict_types=1);

namespace Drupal\fake_soda_scs_manager\ServiceActions;

use Drupal\Core\KeyValueStore\KeyValueStoreInterface;
use Drupal\soda_scs_manager\Entity\SodaScsComponentInterface;
use Drupal\soda_scs_manager\Entity\SodaScsServiceKeyInterface;
use Drupal\soda_scs_manager\ServiceActions\SodaScsSqlServiceActions;

/**
 * SQL service without a database server.
 *
 * The real class runs the mysql client on the database host; this one keeps
 * the databases and users it was asked for in key-value storage and answers
 * with the same result arrays, every command "succeeding". Reading users
 * (getServiceUser) still queries Drupal's own database, as in the parent.
 */
class FakeSqlServiceActions extends SodaScsSqlServiceActions {

  /**
   * Fake state: databases and users.
   */
  private function store(): KeyValueStoreInterface {
    return \Drupal::keyValue('fake_soda_scs_manager.sql');
  }

  /**
   * Adds a name to a list in the fake state.
   */
  private function remember(string $list, string $name): void {
    $names = $this->store()->get($list, []);
    $names[$name] = $name;
    $this->store()->set($list, $names);
  }

  /**
   * Removes a name from a list in the fake state.
   */
  private function forget(string $list, string $name): void {
    $names = $this->store()->get($list, []);
    unset($names[$name]);
    $this->store()->set($list, $names);
  }

  /**
   * Whether a name is in a list of the fake state.
   */
  private function knows(string $list, string $name): bool {
    return isset($this->store()->get($list, [])[$name]);
  }

  /**
   * A successful command result in the parent's format.
   */
  private static function ok(string $command, string|bool $result = ''): array {
    return [
      'command' => 'fake: ' . $command,
      'execStatus' => 0,
      'output' => $result === '' ? [] : [(string) $result],
      'result' => $result,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function createService(SodaScsComponentInterface $component): array {
    $name = (string) $component->get('machineName')->value;
    $this->remember('databases', $name);
    return self::ok('create database ' . $name);
  }

  /**
   * {@inheritdoc}
   */
  public function existService(string $name): array {
    $exists = $this->knows('databases', $name);
    return [
      'command' => 'fake: show databases like ' . $name,
      'execStatus' => 0,
      'output' => $exists ? [$name] : [],
      'result' => $exists,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function renewUserPassword(SodaScsServiceKeyInterface $serviceKey): array {
    return self::ok('alter user password');
  }

  /**
   * {@inheritdoc}
   */
  public function deleteService(SodaScsComponentInterface $component): array {
    $name = (string) $component->get('machineName')->value;
    $this->forget('databases', $name);
    return [
      'message' => $this->t('Delete database @name.', ['@name' => $name]),
      'data' => [],
      'error' => NULL,
      'success' => TRUE,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function createServiceUser(string $dbUser, string $dbUserPassword): array {
    $this->remember('users', $dbUser);
    return self::ok('create user ' . $dbUser);
  }

  /**
   * {@inheritdoc}
   */
  public function existServiceUser(string $dbUser): array {
    // The parent returns the last output line: "1" or "0".
    return self::ok('user exists ' . $dbUser, $this->knows('users', $dbUser) ? '1' : '0');
  }

  /**
   * {@inheritdoc}
   */
  public function grantServiceRights(string $dbUser, string $name, array $rights): array {
    return self::ok('grant on ' . $name . ' to ' . $dbUser);
  }

  /**
   * {@inheritdoc}
   */
  public function revokeServiceRights(string $dbUser, string $name): array {
    return self::ok('revoke on ' . $name . ' from ' . $dbUser);
  }

  /**
   * {@inheritdoc}
   */
  public function flushPrivileges(): array {
    return self::ok('flush privileges');
  }

  /**
   * {@inheritdoc}
   */
  public function cleanServiceUsers(string $dbUser, string|null $dbUserPassword = NULL): array {
    $this->forget('users', $dbUser);
    return [
      'message' => $this->t('User owned no databases, and was deleted'),
      'data' => [],
      'error' => '',
      'success' => TRUE,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function userOwnsAnyDatabases(string $dbUser, string $userPassword) {
    return self::ok('count databases of ' . $dbUser, '0');
  }

  /**
   * {@inheritdoc}
   */
  public function userHasReadWriteAccessToDatabase(string $dbUser, string $dbName, string $dbUserPassword): bool {
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function deleteServiceUser($dbUser) {
    $this->forget('users', $dbUser);
    return self::ok('drop user ' . $dbUser);
  }

}
