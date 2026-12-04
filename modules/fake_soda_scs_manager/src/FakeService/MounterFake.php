<?php

declare(strict_types=1);

namespace Drupal\fake_soda_scs_manager\FakeService;

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * The Drive mounter: the rclone rc API.
 *
 * Mounts are only recorded; their Team Folders appear as empty directories
 * (see showTeamFolders()). The dev-manager points NEXTCLOUD_MOUNTER_RC_URL
 * at mounter.fake.invalid.
 */
final class MounterFake extends FakeServiceBase {

  /**
   * {@inheritdoc}
   */
  public function routes(): array {
    $ok = fn() => self::json([]);
    return [
      self::route('POST', '/core/pid', fn() => self::json(['pid' => 1])),
      self::route('POST', '/core/obscure', fn() => self::json(['obscured' => 'fake-obscured'])),
      self::route('POST', '/mount/listmounts', fn() => $this->listMounts()),
      self::route('POST', '/mount/mount', fn($r) => $this->mount($r)),
      self::route('POST', '/mount/unmount', fn($r) => $this->unmount($r)),
      self::route('POST', '/mount/unmountall', fn() => $this->unmountAll()),
      self::route('POST', '/operations/(?:mkdir|rmdir|purge|deletefile)', $ok),
      self::route('POST', '/vfs/(?:forget|refresh)', $ok),
    ];
  }

  /**
   * The mounts; also rebuilds their directories.
   */
  private function listMounts(): ResponseInterface {
    $this->showTeamFolders();
    return self::json(['mountPoints' => $this->all('mounter.mounts')]);
  }

  /**
   * Records a mount and shows its Team Folders.
   */
  private function mount(RequestInterface $request): ResponseInterface {
    $body = self::body($request);
    $point = (string) ($body['mountPoint'] ?? '');
    $this->store('mounter.mounts')->set($point, [
      'MountPoint' => $point,
      'Fs' => (string) ($body['fs'] ?? ''),
      'MountedOn' => date('c'),
    ]);
    $this->showTeamFolders();
    return self::json([]);
  }

  /**
   * Forgets a mount.
   */
  private function unmount(RequestInterface $request): ResponseInterface {
    $this->store('mounter.mounts')->delete((string) (self::body($request)['mountPoint'] ?? ''));
    return self::json([]);
  }

  /**
   * Forgets every mount.
   */
  private function unmountAll(): ResponseInterface {
    $this->store('mounter.mounts')->deleteAll();
    return self::json([]);
  }

}
