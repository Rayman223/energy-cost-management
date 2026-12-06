<?php

declare(strict_types=1);

$exampleTotal = 1060;
$exampleConsumption = 3500;
?>
<section class="guide-calculator" aria-labelledby="kwh-calculator-title">
  <h2 id="kwh-calculator-title"><?= $this->te('guides.kwh.title') ?></h2>
  <p><?= $this->te('guides.kwh.method') ?></p>
  <p><?= $this->te('guides.kwh.example', [
      'total' => $exampleTotal,
      'consumption' => $exampleConsumption,
      'price' => $this->num($exampleTotal / $exampleConsumption, 3),
  ]) ?></p>

  <form id="kwh-calculator" autocomplete="off" novalidate hidden
        data-ambiguous-error="<?= $this->te('guides.kwh.ambiguous_error') ?>">
    <p id="kwh-number-format"><?= $this->te('guides.kwh.number_format') ?></p>
    <div class="guide-calculator-fields">
      <div>
        <label for="kwh-bill-total"><?= $this->te('guides.kwh.total') ?></label>
        <input id="kwh-bill-total" type="text" inputmode="decimal" required
               aria-describedby="kwh-number-format" data-example="<?= $this->e($exampleTotal) ?>">
        <p id="kwh-total-error" class="guide-calculator-error"
           data-invalid-error="<?= $this->te('guides.kwh.total_error') ?>" hidden></p>
      </div>
      <div>
        <label for="kwh-consumption"><?= $this->te('guides.kwh.consumption') ?></label>
        <input id="kwh-consumption" type="text" inputmode="decimal" required
               aria-describedby="kwh-number-format" data-example="<?= $this->e($exampleConsumption) ?>">
        <p id="kwh-consumption-error" class="guide-calculator-error"
           data-invalid-error="<?= $this->te('guides.kwh.consumption_error') ?>" hidden></p>
      </div>
    </div>
    <div class="guide-calculator-actions">
      <button class="guide-cta-link" type="submit"><?= $this->te('guides.kwh.calculate') ?></button>
      <button id="kwh-load-example" type="button"><?= $this->te('guides.kwh.load_example') ?></button>
    </div>
    <output id="kwh-result" for="kwh-bill-total kwh-consumption"
            data-result="<?= $this->te('guides.kwh.result') ?>"
            data-error="<?= $this->te('guides.kwh.result_error') ?>"></output>
    <p id="kwh-app-link" hidden><a href="<?= $this->e($this->localizedUrl('login')) ?>"><?= $this->te('guides.kwh.track') ?></a></p>
  </form>
</section>
