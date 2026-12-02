<?php

declare(strict_types=1);

namespace Drupal\soda_scs_manager\EventSubscriber;

use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Sends anonymous visitors of manager pages to the login page.
 *
 * The front page is the dashboard, which needs a login. Without this,
 * visitors of / and links into the manager get "Access denied" and no way
 * to log in. After the login they come back to the page they asked for.
 */
class AnonymousManagerLoginRedirectSubscriber implements EventSubscriberInterface {

  /**
   * Path prefix of the manager pages.
   */
  private const MANAGER_PATH_PREFIX = '/soda-scs-manager';

  /**
   * Constructs the subscriber.
   */
  public function __construct(
    protected AccountInterface $currentUser,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      // Before the HTML exception subscribers (-50 and lower) render a 403.
      KernelEvents::EXCEPTION => ['onException', 80],
    ];
  }

  /**
   * Replaces a 403 for an anonymous page view with the login redirect.
   */
  public function onException(ExceptionEvent $event): void {
    if (!$event->isMainRequest()
      || !$event->getThrowable() instanceof AccessDeniedHttpException
      || !$this->currentUser->isAnonymous()
      || !self::isManagerPageView($event->getRequest())) {
      return;
    }
    $request = $event->getRequest();
    $destination = $request->getPathInfo() . ($request->getQueryString() !== NULL ? '?' . $request->getQueryString() : '');
    $loginUrl = Url::fromRoute('user.login', [], ['query' => ['destination' => $destination]])->toString();
    $event->setResponse(new RedirectResponse($loginUrl));
  }

  /**
   * Whether the request is a browser page view of a manager page.
   *
   * JSON endpoints and background requests keep their 403, so scripts see
   * the real answer.
   */
  public static function isManagerPageView(Request $request): bool {
    if (!$request->isMethodSafe() || $request->isXmlHttpRequest() || $request->getRequestFormat() !== 'html') {
      return FALSE;
    }
    if (!str_contains((string) $request->headers->get('Accept', ''), 'text/html')) {
      return FALSE;
    }
    $path = $request->getPathInfo();
    if ($path === '/' || $path === '') {
      return TRUE;
    }
    return $path === self::MANAGER_PATH_PREFIX || str_starts_with($path, self::MANAGER_PATH_PREFIX . '/');
  }

}
