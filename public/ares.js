// Políčko „Najít v ARES“: najde subjekt a doplní pole ve stejném formuláři.
document.querySelectorAll('.ares').forEach(function (box) {
  if (box.dataset.ready) return; box.dataset.ready = 1;
  var map = JSON.parse(box.dataset.map), full = box.dataset.full === '1';
  var inp = box.querySelector('input'), btn = box.querySelector('button'), out = box.querySelector('.ares-out');
  function say(t) { out.textContent = t; }
  function fill(s) {
    var form = box.closest('form');
    Object.keys(map).forEach(function (k) {
      var el = form.elements[map[k]]; if (!el || s[k] === undefined) return;
      if (s[k] !== '' || k.indexOf('signer') !== 0) el.value = s[k];   // prázdné přepíše i starý údaj, jen podepisující osoba zůstane
    });
    say('Doplněno: ' + s.name + ' – zkontroluj údaje a ulož.' + (s.ended ? ' POZOR, podle ARES už subjekt zanikl.' : ''));
  }
  function find(q) {
    say('Hledám…'); btn.disabled = true;
    fetch('ares.php?q=' + encodeURIComponent(q) + (full ? '&full=1' : ''), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (d.error) return say(d.error);
        if (!d.items.length) return say('Nic nenalezeno.');
        if (d.items.length === 1 && (!full || d.items[0].court !== undefined)) return fill(d.items[0]);
        if (d.items.length === 1) return find(d.items[0].ico);
        say('Vyber:');
        d.items.forEach(function (s) {
          var p = document.createElement('div'), b = document.createElement('button');
          b.type = 'button'; b.className = 'lnk'; b.textContent = s.name;
          b.onclick = function () { full ? find(s.ico) : fill(s); };
          p.append(b, ' ' + s.ico + ', ' + s.addr + (s.ended ? ' (zaniklý)' : '')); out.append(p);
        });
      })
      .catch(function () { say('Hledání se nepovedlo, vyplň údaje ručně.'); })
      .finally(function () { btn.disabled = false; });
  }
  btn.onclick = function () { if (inp.value.trim()) find(inp.value.trim()); };
  inp.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); btn.click(); } });
});
