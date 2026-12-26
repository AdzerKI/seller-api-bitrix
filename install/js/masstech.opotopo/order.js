document.addEventListener('click', (event) => {
  if (!(event.target instanceof Element)) return;
  const block = event.target.closest('[data-opotopo-order]');
  if (!block) return;
  const button = event.target.closest('[data-opotopo-action]');
  if (!button) return;
  const data = new FormData();
  data.append('orderId', block.dataset.opotopoOrder);
  block.querySelectorAll('input[name], select[name], textarea[name]').forEach((field) => {
    if (!field.closest('template')) data.append(field.name, field.value);
  });
  const error = block.querySelector('[data-opotopo-error]');
  button.disabled = true;
  BX.ajax.runAction('masstech:opotopo.Controller.Fulfillment.' + button.dataset.opotopoAction, { data })
    .then(() => window.location.reload(), (response) => {
      button.disabled = false;
      error.textContent = response.errors.map((item) => item.message).join('\n');
      error.hidden = false;
    });
});
