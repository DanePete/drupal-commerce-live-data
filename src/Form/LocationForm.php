<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Form;

use Drupal\commerce_live_data\Entity\LocationInterface;
use Drupal\Core\Entity\EntityForm;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Form\FormStateInterface;

/**
 * Adds and edits live data locations.
 */
class LocationForm extends EntityForm {

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function form(array $form, FormStateInterface $form_state): array {
    $form = parent::form($form, $form_state);
    $location = $this->entity;
    assert($location instanceof LocationInterface);
    $form['label'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Name shown to customers'),
      '#default_value' => $location->label(),
      '#required' => TRUE,
      '#maxlength' => 255,
    ];
    $form['id'] = [
      '#type' => 'machine_name',
      '#default_value' => $location->id(),
      '#machine_name' => ['exists' => [$this, 'exists']],
      '#disabled' => !$location->isNew(),
    ];
    $form['code'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Provider code'),
      '#description' => $this->t('The code the availability provider uses for this location, such as a warehouse number.'),
      '#default_value' => $location->getCode(),
      '#required' => TRUE,
      '#maxlength' => 64,
    ];
    $form['status'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Enabled'),
      '#description' => $this->t('Disabled locations are neither shown nor counted.'),
      '#default_value' => $location->status(),
    ];
    $form['weight'] = [
      '#type' => 'number',
      '#title' => $this->t('Weight'),
      '#description' => $this->t('Locations are listed by weight.'),
      '#default_value' => $location->getWeight(),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);
    $code = trim((string) $form_state->getValue('code'));
    $existing = $this->entityTypeManager->getStorage('commerce_live_data_location')->loadByProperties(['code' => $code]);
    unset($existing[(string) $this->entity->id()]);
    if ($existing !== []) {
      $form_state->setErrorByName('code', $this->t('Another location already uses the code %code.', ['%code' => $code]));
    }
  }

  /**
   * {@inheritdoc}
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The location.
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  protected function copyFormValuesToEntity(EntityInterface $entity, array $form, FormStateInterface $form_state): void {
    assert($entity instanceof LocationInterface);
    $entity->set('label', trim((string) $form_state->getValue('label')));
    if ($entity->isNew()) {
      $entity->set('id', (string) $form_state->getValue('id'));
    }
    $entity->setCode(trim((string) $form_state->getValue('code')));
    $entity->setStatus((bool) $form_state->getValue('status'));
    $entity->setWeight((int) $form_state->getValue('weight'));
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function save(array $form, FormStateInterface $form_state): int {
    $result = parent::save($form, $form_state);
    $this->messenger()->addStatus($this->t('Saved the %label location.', ['%label' => (string) $this->entity->label()]));
    $form_state->setRedirectUrl($this->entity->toUrl('collection'));
    return $result;
  }

  /**
   * Checks whether a machine name is taken.
   */
  public function exists(string $id): bool {
    return $this->entityTypeManager->getStorage('commerce_live_data_location')->load($id) !== NULL;
  }

}
