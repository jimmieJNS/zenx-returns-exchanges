<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/**
 * Adds a Returns & Exchanges link to My Account pages and a
 * "Return items" button on order detail, without core edits.
 */
class zcObserverZenxReturns extends base
{
    public function __construct() { $this->attach($this, ['NOTIFY_FOOTER_END']); }
    public function update(&$class, $eventID, $paramsArray = [])
    {
        global $current_page_base;
        $accountPages = ['account', 'account_history', 'account_history_info', 'account_edit', 'address_book'];
        if (!in_array($current_page_base ?? '', $accountPages, true)) return;
        if (!class_exists('ZenxReturnsManager')) require_once __DIR__ . '/../ZenxReturnsManager.php';
        if (!ZenxReturnsManager::enabled()) return;
        // zen_href_link returns &amp; for HTML hrefs; decode for JS use or
        // the browser requests amp;order_id=... and the order is lost.
        $url = html_entity_decode(zen_href_link('zenx_returns'), ENT_QUOTES, 'UTF-8');
        $orderUrl = '';
        if ($current_page_base === 'account_history_info' && !empty($_GET['order_id'])) {
            $orderUrl = html_entity_decode(zen_href_link('zenx_returns', 'order_id=' . (int)$_GET['order_id']), ENT_QUOTES, 'UTF-8');
        }
        ?>
<script>
(function(){
  var url = <?php echo json_encode($url); ?>;
  var orderUrl = <?php echo json_encode($orderUrl); ?>;
  function addReturnsLink(){
    if (document.querySelector('a[href*="main_page=zenx_returns"]')) return;
    // Stock Zen Cart account list is #myAccountGen inside
    // #accountLinksWrapper; other templates use the class names.
    // Never use a generic ul.nav: that matches the header nav first.
    var list = document.querySelector(
      '#myAccountGen, #accountLinksWrapper ul, .accountNav, #accountLinks, .myAccountLinks'
    );
    var a = document.createElement('a');
    a.href = url; a.textContent = 'Returns & Exchanges';
    if (list) {
      var li = document.createElement('li');
      li.appendChild(a); list.appendChild(li);
    } else {
      // Account sub-pages without the link list: add a visible
      // link at the top of the main content column.
      var host = document.querySelector('#accountDefault, .centerColumn');
      if (host) {
        var p = document.createElement('p');
        p.appendChild(a);
        host.insertBefore(p, host.firstChild);
      }
    }
    if (orderUrl) {
      var host2 = document.querySelector('.centerColumn') || document.body;
      var p2 = document.createElement('p');
      var btn = document.createElement('a');
      btn.href = orderUrl; btn.className = 'btn btn-primary';
      btn.textContent = 'Return items from this order';
      p2.appendChild(btn); host2.appendChild(p2);
    }
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', addReturnsLink);
  } else {
    addReturnsLink();
  }
})();
</script>
        <?php
    }
}
