<?php

return [
    // OTP
    'otp_subject_verify_email' => '验证你的邮箱地址',
    'otp_subject_change_email' => '确认你的新邮箱地址',
    'otp_subject_reset_password' => '重设你的密码',
    'otp_code' => '你的验证码是：:code',
    'otp_expires' => '此验证码将在 :minutes 分钟后失效。',
    'otp_ignore' => '如果不是你本人操作，可忽略此邮件。',

    // Welcome
    'welcome_subject' => '欢迎来到 Bookly',
    'hello_greeting' => ':name，你好：',
    'welcome_greeting' => '欢迎你，:name！',
    'welcome_line1' => '你的 Bookly 账户已准备就绪。现在可以将图书加入购物车，并选择货到付款或 Bakong KHQR 下单。',
    'welcome_line2' => '订单的每一个节点我们都会发邮件通知你：确认下单、已发货（附配送说明）、已送达以及退货进度。',
    'welcome_closing' => '祝你阅读愉快！',

    // Order Placed
    'order_placed_subject' => '订单已确认：:number',
    'order_placed_greeting' => '感谢你的订购，:name！',
    'order_number' => '订单号：:number',
    'subtotal' => '商品小计：:amount 美元',
    'discount' => '优惠：-:amount 美元',
    'shipping' => '运费：:amount 美元',
    'total' => '合计：:amount 美元',
    'payment_cod' => '付款方式：货到付款。',
    'delivery_to' => '配送至：:recipient，:address，:city，:country',
    'view_order' => '查看订单',

    // Order Status Changed
    'order_processing_subject' => '我们正在打包你的订单 :number',
    'order_processing_intro' => '好消息：你的订单已确认，我们正在为你备货打包。',
    'order_shipped_subject' => '你的订单 :number 已发货',
    'order_shipped_intro' => '你的订单已发货，正在配送途中。',
    'order_delivered_subject' => '你的订单 :number 已送达',
    'order_delivered_intro' => '你的订单已送达，感谢你在 Bookly 购书！',
    'order_cancelled_subject' => '你的订单 :number 已取消',
    'order_cancelled_intro' => '你的订单已取消。',
    'shop_note' => '店铺留言：:note',
    'receipt_delivered' => '收据：合计 :total 美元（商品小计 :subtotal，运费 :shipping，优惠 :discount），货到付款已结清。',
    'return_prompt' => '如果图书有任何问题，可在退货期限内前往你的账户申请退货。',
    'order_cancelled_footer' => '相关库存及优惠码使用额度已释放。如非本人操作，请联系客服。',

    // Return Updated
    'return_requested_subject' => '已收到你为订单 :number 提交的退货申请',
    'return_requested_intro' => '我们已收到你的退货申请，审核后会通过邮件通知结果。',
    'return_approved_subject' => '订单 :number 的退货申请已通过',
    'return_approved_intro' => '你的退货申请已通过，请按与店铺约定的方式退回图书。',
    'return_rejected_subject' => '订单 :number 的退货申请未通过',
    'return_rejected_intro' => '很抱歉，你的退货申请未通过审核。',
    'return_refunded_subject' => '订单 :number 的退款已完成',
    'return_refunded_intro' => '我们已收到退回的图书并完成退款。',
    'refund_amount' => '退款金额：:amount 美元（原运费不予退还）。',

    // Security & Account
    'security_password_reset_subject' => '你的 Bookly 密码已重置',
    'security_password_reset_body' => '你的 Bookly 账户刚刚通过发往此邮箱的验证码重置了密码，所有设备均已退出登录。',
    'security_password_changed_subject' => '你的 Bookly 密码已修改',
    'security_password_changed_body' => '你的 Bookly 账户密码刚刚被修改，其他设备已退出登录。',
    'security_new_device_subject' => '你的 Bookly 账户有新设备登录',
    'security_new_device_body' => '你的 Bookly 账户在金边时间 :at 于新设备（:device，IP：:ip）登录。你可以前往「账户 → 登录与安全」查看并退出任意设备。',
    'security_ignore' => '如果是你本人操作，无需任何处理。',
    'security_alert' => '如果不是你本人操作，请立即重置密码并联系我们。',
    'account_reopened_subject' => '你的 Bookly 账户已重新开启',
    'account_reopened_line1' => '我们已重新开启你此前注销的 Bookly 账户，你可以按原方式登录。',
    'account_reopened_line2' => '你的历史订单均已保留；注销时清除的评价、收藏夹和购物车无法恢复。',
    'account_reopened_line3' => '如果你并未申请重新开启账户，请回复此邮件或联系我们，我们会再次将其关闭。',

    // Price drop (wishlist, opt-in)
    'price_drop_subject' => '《:title》降价了',
    'price_drop_greeting' => '好消息，:name！',
    'price_drop_intro' => '你收藏夹中的图书降价了：《:title》（:format），价格从 :old 降至 :new。',
    'price_drop_action' => '查看图书',
    'price_drop_outro' => '你收到此邮件是因为开启了降价提醒。随时可在账户中关闭：:url',
    'format_paperback' => '平装',
    'format_hardcover' => '精装',
    'format_ebook' => '电子书',
    'format_audiobook' => '有声书',

    // Back in Stock
    'back_in_stock_subject' => '《:title》到货了！',
    'back_in_stock_greeting' => '好消息，:name！',
    'back_in_stock_intro' => '你订阅到货提醒的图书已补货：《:title》（:format）。',
    'back_in_stock_action' => '查看图书',
    'back_in_stock_outro' => '库存有限，欢迎尽快下单选购。',

    // Newsletter
    'newsletter_confirm_subject' => '确认订阅 Bookly 邮件通知',
    'newsletter_confirm_greeting' => '你好！',
    'newsletter_confirm_intro' => '感谢订阅 Bookly 邮件通知。请点击下方按钮确认邮箱，即可接收新书与优惠资讯。',
    'newsletter_confirm_action' => '确认订阅',
    'newsletter_confirm_outro' => '如果你并未订阅，可忽略此邮件。',
    'newsletter_unsubscribe_notice' => '你收到此邮件是因为订阅了 Bookly 邮件通知。',
    'newsletter_unsubscribe_action' => '退订邮件通知',
    'refund_cash' => '退款已通过现金退还。',
    'refund_bank_transfer' => '退款已通过银行转账退还。',
    'refund_bank_transfer_reference' => '退款已通过银行转账退还（参考编号：:reference）。',
    'refund_store_credit' => '退款已发放为店铺余额：结算时输入兑换码 :code 可抵扣 :amount 美元，有效期至 :date（限用一次）。',
    'security_telegram_sign_in_subject' => '你的 Bookly 账户通过 Telegram 登录',
    'security_telegram_sign_in_body' => '你的 Bookly 账户在金边时间 :at 通过 Telegram 登录。如非本人操作，请打开 Bookly 机器人并点击「:button」，或联系我们。',
    'security_telegram_shop_subject' => '已启用 Telegram 购书关联',
    'security_telegram_shop_body' => '手机号 :phone 已将你的 Bookly 账户关联至 Telegram 对话，现可通过该对话使用购物车并下单。如非本人操作，请立即重置密码并联系我们。',
    'security_phone_added_subject' => '你的 Bookly 账户已添加手机号',
    'security_phone_added_body' => '现在可以使用 :phone 通过 Telegram 登录你的 Bookly 账户。如非本人操作，请立即重置密码并联系我们。',
    'security_email_changed_subject' => '你的 Bookly 邮箱已更改',
    'security_email_changed_body' => '你的 Bookly 账户邮箱已更改为 :email，之后的登录和订单邮件都将发送到该邮箱。',
    'security_connected_subject' => '已为你的 Bookly 账户绑定 :name',
    'security_connected_body' => '现在你可以使用 :name 登录 Bookly。',
    'security_disconnected_subject' => '已解除 :name 与 Bookly 账户的绑定',
    'security_disconnected_body' => '你将无法再使用 :name 登录 Bookly。',

    // Cart reminder
    'cart_reminder_subject' => '购物车里的图书还在等你',
    'cart_reminder_greeting' => ':name，你好：',
    'cart_reminder_intro' => '你的 Bookly 购物车中还有以下图书：',
    'cart_reminder_more' => '{1} …以及另外 1 本图书|[2,*] …以及另外 :count 本图书',
    'cart_reminder_action' => '前往我的购物车',
    'cart_reminder_outro' => '价格和库存可能会变动，准备好时欢迎回来结算。我们仅提醒这一次。',
    'cart_reminder_stop' => '停止接收购物车提醒邮件',

    // Pre-orders
    'preorder_released_subject' => '你预订的图书已发售：《:title》',
    'preorder_released_intro' => '好消息！你预订的《:title》已正式发售，你的订单 :number 正在准备发货。',
    'preorder_delayed_subject' => '发售日期更新：《:title》',
    'preorder_delayed_intro' => '你预订的《:title》预计发售日期已更新为 :date。',

    // Reward coupons
    'reward_earned_subject' => '感谢惠顾！下次下单享 :percent% 优惠',
    'reward_earned_intro' => '感谢你的订购，为你送上可用于下次下单的 :percent% 折扣券。',
    'reward_ending_subject' => '你的 :percent% 优惠券即将到期',
    'reward_ending_intro' => '你下次下单可用的 :percent% 优惠券即将到期，别错过哦。',
    'reward_code' => '你的优惠码：**:code**（仅限本人账户使用一次）。',
    'reward_cap' => '最高可减 $:amount。',
    'reward_until' => '请于 :date 前使用，在购物车或结算页输入即可。',
    'reward_action' => '去挑下一本书',
];
