(function () {
  'use strict';
  var card = document.getElementById('food-absence-warning-settings');
  var field = document.getElementById('food-warning-template');
  if (!card || !field) return;
  card.addEventListener('click', function (event) {
    var button = event.target.closest('[data-food-warning-token]');
    if (!button || !card.contains(button)) return;
    var token = '{' + button.dataset.foodWarningToken + '}';
    var start = field.selectionStart, end = field.selectionEnd;
    if (field.value.length - (end - start) + token.length > field.maxLength) {
      field.focus();
      field.setCustomValidity('برای درج فیلد، متن پیام را کوتاه‌تر کنید.');
      field.reportValidity();
      field.setCustomValidity('');
      return;
    }
    field.setRangeText(token, start, end, 'end');
    field.focus();
    field.dispatchEvent(new Event('input', {bubbles:true}));
  });
})();
