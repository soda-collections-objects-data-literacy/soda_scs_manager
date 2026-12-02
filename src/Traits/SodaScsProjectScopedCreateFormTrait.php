<?php

declare(strict_types=1);

namespace Drupal\soda_scs_manager\Traits;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Element;
use Drupal\Core\Url;

/**
 * Makes a project mandatory on application create forms.
 *
 * Every application belongs to exactly one project of the current user. With
 * ?project= the project is fixed; otherwise the user picks one of their
 * projects. Without any project the form is replaced by a hint to create one.
 *
 * Expects the using form to provide $currentUser, $entityTypeManager,
 * getRequest() and t().
 */
trait SodaScsProjectScopedCreateFormTrait {

  /**
   * Form element that lets the user pick one of their projects.
   */
  private const PROJECT_SELECT_ELEMENT = 'scsProject';

  /**
   * Header the wizard and the add-application popup send with their posts.
   */
  private const FETCH_REQUEST_HEADER = 'X-Soda-Scs-Form-Fetch';

  /**
   * Whether ?deferProject=1 should render the form without a project choice.
   *
   * Only the string "1" counts, so a stray flag cannot hide the picker.
   *
   * @param mixed $deferProject
   *   The raw deferProject query value.
   *
   * @return bool
   *   TRUE when the create-project wizard is collecting fields first.
   */
  public static function queryDefersProjectSelection(mixed $deferProject): bool {
    return $deferProject === '1';
  }

  /**
   * Whether the wizard only asks the server to validate the form.
   *
   * ?deferProject=1&validateOnly=1: the create-project wizard checks an
   * application step before the project exists. Nothing is saved, and the
   * checks that need the project run again when the form is really sent.
   *
   * @return bool
   *   TRUE when both query values are the string "1".
   */
  protected function isValidateOnlyRequest(): bool {
    $request = $this->getRequest();
    return $request
      && self::queryDefersProjectSelection($request->query->get('deferProject'))
      && $request->query->get('validateOnly') === '1';
  }

  /**
   * Whether the form was posted in the background (wizard, popup).
   *
   * The scripts send this header; they read the reason of a failure from
   * the returned form markup.
   */
  protected function isFetchRequest(): bool {
    $request = $this->getRequest();
    return $this->isValidateOnlyRequest()
      || ($request && $request->headers->get(self::FETCH_REQUEST_HEADER) === '1');
  }

  /**
   * Validate handler: puts form-level errors into the form markup.
   *
   * Errors without a field (setErrorByName('')) only reach the messenger,
   * and whether the page prints the messages depends on the theme. For a
   * background request the scripts would see no reason and take a failed
   * check for a passed one. Runs after all other validate handlers.
   */
  public function exposeFormLevelErrors(array &$form, FormStateInterface $form_state): void {
    $error = $form_state->getErrors()[''] ?? NULL;
    if ($error === NULL || !$this->isFetchRequest()) {
      return;
    }
    // Added after the build, so #parents is set here: the form error
    // handler reads it from every element.
    $form['soda_scs_form_level_error'] = [
      '#type' => 'container',
      '#weight' => -1000,
      '#parents' => ['soda_scs_form_level_error'],
      '#attributes' => [
        'class' => ['messages', 'messages--error'],
        'role' => 'alert',
      ],
      'message' => [
        '#markup' => $error,
        '#parents' => ['soda_scs_form_level_error', 'message'],
      ],
    ];
  }

  /**
   * Registers exposeFormLevelErrors() after the form's own validation.
   *
   * The form builder appends ::validateForm only after buildForm() returned,
   * so the handler is added in #after_build, which runs later. Listing
   * ::validateForm here would run the validation twice.
   */
  protected function addFormLevelErrorHandler(array &$form): void {
    $form['#after_build'][] = '::appendFormLevelErrorHandler';
  }

  /**
   * After-build callback: puts exposeFormLevelErrors() last in #validate.
   */
  public function appendFormLevelErrorHandler(array $form, FormStateInterface $form_state): array {
    $form['#validate'] = $form['#validate'] ?? [];
    if (!in_array('::exposeFormLevelErrors', $form['#validate'], TRUE)) {
      $form['#validate'][] = '::exposeFormLevelErrors';
    }
    return $form;
  }

  /**
   * Submit handler of a validate-only request: rebuild, never save.
   *
   * The rebuilt form carries no error message, which tells the wizard that
   * the step is valid.
   */
  public function submitValidateOnly(array &$form, FormStateInterface $form_state): void {
    $form_state->setRebuild();
  }

  /**
   * {@inheritdoc}
   *
   * A validate-only request has no project yet, so the required
   * partOfProjects field is not reported.
   */
  protected function getEditedFieldNames(FormStateInterface $form_state) {
    $fieldNames = parent::getEditedFieldNames($form_state);
    if (!$this->isValidateOnlyRequest()) {
      return $fieldNames;
    }
    return array_values(array_diff($fieldNames, ['partOfProjects']));
  }


  /**
   * Copies the chosen project into the partOfProjects form value.
   *
   * Call before parent::validateForm() so the entity is built with it.
   *
   * @return int|string|null
   *   The project ID, or NULL when none was chosen (an error is set) or the
   *   request only validates.
   */
  protected function applySelectedProject(FormStateInterface $form_state): int|string|null {
    if ($this->isValidateOnlyRequest()) {
      return NULL;
    }
    $projectId = $this->resolveSelectedProjectId($form_state);
    if ($projectId === NULL) {
      $form_state->setErrorByName(self::PROJECT_SELECT_ELEMENT, $this->t('Choose the project this application belongs to.'));
      return NULL;
    }
    $form_state->setValue('partOfProjects', [['target_id' => $projectId]]);
    return $projectId;
  }

  /**
   * Adds the project choice, or replaces the form when there is no project.
   */
  protected function buildProjectScope(array &$form): void {
    if (!isset($form['partOfProjects'])) {
      return;
    }
    $this->addFormLevelErrorHandler($form);
    $form['partOfProjects']['#access'] = FALSE;

    // The create-project wizard collects application fields before a project
    // exists. This only skips the project picker; saving still requires one.
    $request = $this->getRequest();
    if ($request && self::queryDefersProjectSelection($request->query->get('deferProject'))) {
      if ($this->isValidateOnlyRequest() && isset($form['actions'])) {
        foreach (Element::children($form['actions']) as $key) {
          $form['actions'][$key]['#submit'] = ['::submitValidateOnly'];
        }
      }
      return;
    }

    $requestedProjectId = $this->resolveRequestedProjectId();
    if ($requestedProjectId !== NULL) {
      $form['partOfProjects']['widget']['#default_value'] = [$requestedProjectId];
      return;
    }

    $options = $this->ownedProjectOptions();
    if ($options === []) {
      foreach (Element::children($form) as $key) {
        $form[$key]['#access'] = FALSE;
      }
      $form['projectRequired'] = [
        '#type' => 'container',
        '#weight' => -100,
        '#attributes' => ['class' => ['soda-scs-manager--project-required']],
        'message' => [
          '#markup' => '<p>' . $this->t('Applications always belong to a project. Create a project first, then add the application from the project page.') . '</p>',
        ],
        'link' => [
          '#type' => 'link',
          '#title' => $this->t('Create a project'),
          '#url' => Url::fromRoute('entity.soda_scs_project.add_form', ['bundle' => 'soda_scs_project']),
          '#attributes' => ['class' => ['button', 'button--primary']],
        ],
      ];
      return;
    }

    $form[self::PROJECT_SELECT_ELEMENT] = [
      '#type' => 'select',
      '#title' => $this->t('Project'),
      '#description' => $this->t('The application belongs to this project. Its members get access.'),
      '#options' => $options,
      '#empty_option' => $this->t('- Select a project -'),
      '#default_value' => count($options) === 1 ? array_key_first($options) : NULL,
      '#required' => TRUE,
      '#weight' => -50,
    ];
  }

  /**
   * Projects owned by the current user, keyed by ID and sorted by label.
   *
   * @return array<int|string, string>
   *   Project labels keyed by project ID.
   */
  protected function ownedProjectOptions(): array {
    $storage = $this->entityTypeManager->getStorage('soda_scs_project');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('owner', $this->currentUser->id())
      ->sort('label')
      ->execute();
    $options = [];
    foreach ($storage->loadMultiple($ids) as $project) {
      $options[$project->id()] = (string) $project->label();
    }
    return $options;
  }

  /**
   * The ?project= value, if the current user owns that project.
   */
  protected function resolveRequestedProjectId(): int|string|null {
    $requestedProjectId = $this->getRequest()->query->get('project');
    if ($requestedProjectId === NULL || $requestedProjectId === '') {
      return NULL;
    }
    /** @var \Drupal\soda_scs_manager\Entity\SodaScsProjectInterface|null $project */
    $project = $this->entityTypeManager
      ->getStorage('soda_scs_project')
      ->load($requestedProjectId);
    if ($project && (int) $project->getOwnerId() === (int) $this->currentUser->id()) {
      return $project->id();
    }
    return NULL;
  }

  /**
   * The project for the new application: ?project= or the user's choice.
   */
  protected function resolveSelectedProjectId(FormStateInterface $form_state): int|string|null {
    $requestedProjectId = $this->resolveRequestedProjectId();
    if ($requestedProjectId !== NULL) {
      return $requestedProjectId;
    }
    $selected = $form_state->getValue(self::PROJECT_SELECT_ELEMENT);
    if ($selected === NULL || $selected === '') {
      return NULL;
    }
    return array_key_exists($selected, $this->ownedProjectOptions()) ? $selected : NULL;
  }

}
