# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 Jameson Grieve
"""Pre-orders from the product page to their release, on a real WordPress and WooCommerce.

python3 -I tests/WordPress <site url>, with WP set to the wp command.
"""

import sys

from shop import Shop, at, together

VISITORS = 12
SETUP = r"""
use WooPreOrders\Payment;
use WooPreOrders\PreOrder;
use WooPreOrders\Wp\PreOrders;
$make = static function (string $name, ?PreOrder $preOrder): int {
    $product = new WC_Product_Simple();
    $product->set_name($name);
    $product->set_regular_price('30');
    if ($preOrder !== null) {
        $product->set_manage_stock(true);
        $product->set_stock_quantity(0);
        PreOrders::apply($product, $preOrder);
    }
    return $product->save();
};
$date = new DateTimeImmutable('2999-03-01T12:00:00Z');
echo wp_json_encode([
    'plain' => $make('Plain lamp', null),
    'soon' => $make('Soon lamp', new PreOrder($date, 'Ships {date}', 5)),
    'last' => $make('Last lamp', new PreOrder($date, null, 1)),
    'later' => $make('Later lamp', new PreOrder($date, null, null, Payment::OnRelease)),
]);
"""

DECLINE = r"""
wp_mkdir_p(WP_CONTENT_DIR . '/mu-plugins');
file_put_contents(WP_CONTENT_DIR . '/mu-plugins/decline.php', '<?php add_action(
    "woocommerce_rest_checkout_process_payment_with_context",
    static function () { throw new Exception("Declined"); }, 1);');
"""


def order(shop: Shop, answer: object) -> int:
    """Read the number of the order a checkout made; 0 when there is none."""
    number = at(answer, "order_id") if isinstance(answer, dict) else None
    shop.check("the order goes through", passed=isinstance(number, int), found=answer)
    return number if isinstance(number, int) else 0


def stands(shop: Shop, what: str, number: int, expected: str) -> None:
    """Check an order's status."""
    status = shop.php(f"$order = wc_get_order({number}); echo $order ? $order->get_status() : 'none';")
    shop.check(what, passed=status == expected, found=status)


def ordered(shop: Shop, product: str) -> str:
    """Read how many of a product are taken, from the table itself."""
    return shop.php(f"echo implode(',', get_post_meta({shop.id[product]}, '_wcpo_ordered'));")


def limit(shop: Shop) -> None:
    """Five can be pre-ordered, whichever way they get into the cart."""
    page = shop.visitor().page(shop.id["soon"])
    shop.check(
        "a product out of stock can be pre-ordered", passed="Ships March 1, 2999" in page and "Pre-order" in page
    )
    who = shop.visitor()
    code, answer = who.add(shop.id["soon"], 6)
    shop.check("six of five can't be added", passed=code >= 400 and who.lines() == [], found=answer)
    who.add(shop.id["soon"], 2)
    who.change(0, 6)
    code, answer = who.pay()
    told = "Only 5 of Soon lamp" in str(answer)
    shop.check("nor ordered by raising the quantity in the cart", passed=code >= 400 and told, found=answer)
    who.change(0, 5)
    number = order(shop, who.pay()[1])
    shop.check("five can be ordered", passed=ordered(shop, "soon") == "5", found=ordered(shop, "soon"))
    page = shop.visitor().page(shop.id["soon"])
    shop.check("then the page says they are taken", passed="Pre-orders are full" in page or "Out of stock" in page)
    shop.php(f"wc_get_order({number})->update_status('cancelled');")
    shop.check("a cancelled order gives them back", passed=ordered(shop, "soon") == "0", found=ordered(shop, "soon"))


def last(shop: Shop) -> None:
    """Twelve people want the last one at the same moment."""
    people = [shop.visitor() for _ in range(VISITORS)]
    added = [who.add(shop.id["last"])[0] for who in people]
    shop.check("all twelve have it in a cart", passed=added == [201] * VISITORS, found=added)
    answers = together([who.pay for who in people])
    sold = [answer for code, answer in answers if code == 200]
    shop.check("one of twelve gets it", passed=len(sold) == 1, found=answers)
    refused = [(code, str(at(answer, "message"))) for code, answer in answers if code != 200]
    told = len(refused) == VISITORS - 1 and all(code == 409 and "Last lamp" in why for code, why in refused)
    shop.check("the others are told why", passed=told, found=refused)
    shop.check("and one is counted", passed=ordered(shop, "last") == "1", found=ordered(shop, "last"))


def again(shop: Shop) -> None:
    """Try a payment again that failed: the visitor's own unit isn't in their way."""
    shop.php("foreach (wc_get_orders(['limit' => -1]) as $order) { $order->update_status('cancelled'); }")
    who = shop.visitor()
    who.add(shop.id["last"])
    shop.php(DECLINE)
    code, answer = who.pay()
    shop.check("the payment is declined", passed=code >= 400 and "Declined" in str(answer), found=answer)
    shop.php("unlink(WP_CONTENT_DIR . '/mu-plugins/decline.php');")
    order(shop, who.pay()[1])
    shop.check("and it is still counted once", passed=ordered(shop, "last") == "1", found=ordered(shop, "last"))


def on_release(shop: Shop) -> None:
    """Order a product that is paid on release: alone in its cart, unpaid now, and asked for once released."""
    who = shop.visitor()
    who.add(shop.id["plain"])
    code, answer = who.add(shop.id["later"])
    shop.check("it can't join a cart that is paid now", passed=code >= 400 and len(who.lines()) == 1, found=answer)
    who = shop.visitor()
    who.add(shop.id["later"])
    needs = at(who.store("cart")[1], "needs_payment")
    shop.check("on its own nothing is paid at checkout", passed=needs is False, found=needs)
    number = order(shop, who.pay("")[1])
    stands(shop, "the order waits as pre-ordered", number, "pre-ordered")
    later = shop.id["later"]
    shop.php(f"WooPreOrders\\Wp\\PreOrders::set({later}, null); do_action('wcpo_release_product', {later});")
    stands(shop, "released, it waits for payment", number, "pending")


def paid(shop: Shop) -> None:
    """Pay for a pre-order: it waits for its release, then is processed."""
    who = shop.visitor()
    who.add(shop.id["soon"])
    number = order(shop, who.pay()[1])
    shop.php(f"wc_get_order({number})->payment_complete('demo');")
    stands(shop, "paid, it waits as pre-ordered", number, "pre-ordered")
    shop.php("do_action('wcpo_release_sweep');")
    stands(shop, "and goes on waiting", number, "pre-ordered")
    past = "new WooPreOrders\\PreOrder(new DateTimeImmutable('2020-01-01T00:00:00Z'))"
    shop.php(f"WooPreOrders\\Wp\\PreOrders::set({shop.id['soon']}, {past}); do_action('wcpo_release_sweep');")
    stands(shop, "after the date it is processed", number, "processing")


def main() -> int:
    """Run every check; 1 when one failed."""
    shop = Shop(sys.argv[1], SETUP)
    limit(shop)
    last(shop)
    again(shop)
    on_release(shop)
    paid(shop)
    return shop.finish("WooPreOrders", "wp-woo-pre-orders")


if __name__ == "__main__":
    sys.exit(main())
