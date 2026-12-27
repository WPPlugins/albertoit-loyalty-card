(function () {
  'use strict';
  var card = document.getElementById('aitt-qr');
  if (!card || typeof qrcode !== 'function') return;
  var qr = qrcode(0, 'M');
  qr.addData(card.getAttribute('data-qr'));
  qr.make();
  card.innerHTML = qr.createSvgTag(5, 20);
  card.setAttribute('role','img');
  card.setAttribute('aria-label','QR');
}());
