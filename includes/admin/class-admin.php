<?php
/**
 * WooCommerce → Payoutproof.
 *
 * Three tabs, in the order a merchant actually needs them: what was detected,
 * what the payouts reconcile to, and where each bucket posts in their chart.
 *
 * No build step and no bundled JS. The journal preview is a <details> element,
 * which expands without script, works with a keyboard and survives every
 * admin theme. A payout table is not worth a toolchain.
 *
 * Both editions use this screen (since 0.5.0). The free edition (no trial or
 * licence, or the free zip) presents: every payout reconciled, the journal
 * entry behind it, the period activity, the chart of accounts and the
 * connection settings. The CSV export is the paid edition's and lives in
 * premium/; the class_exists() check in paid() is what makes the free zip
 * work, since it has no premium/ at all.
 */

defined( 'ABSPATH' ) || exit;

class Payoutproof_Admin {

	private const SLUG = 'payoutproof';
	private const CAP  = 'manage_woocommerce';

	/**
	 * Why a probe failed, per adapter, for the run that just happened.
	 *
	 * The registry fires payoutproof_probe_failed and moves on, which is
	 * right — it has no business knowing about screens. The admin listens
	 * because it is the thing with a screen, and keeps the answers in a
	 * property rather than a transient: detect() runs during this very
	 * request, so there is nothing to persist and nothing to go stale.
	 *
	 * @var array<string,string> basename or class name => error code
	 */
	private array $probe_failures = array();

	public function __construct(
		private Payoutproof_Adapter_Registry $registry
	) {
		add_action(
			'payoutproof_probe_failed',
			function ( string $source, string $error ): void {
				$this->probe_failures[ $source ] = $error;
			},
			10,
			2
		);
	}

	public function boot(): void {
		add_action( 'admin_menu', array( $this, 'menu' ), 20 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_post_payoutproof_save_map', array( $this, 'handle_save_map' ) );
		add_action( 'admin_post_payoutproof_code_types', array( $this, 'handle_code_types' ) );
		add_action( 'admin_post_payoutproof_save_key', array( $this, 'handle_save_key' ) );
		add_action( 'admin_post_payoutproof_forget_key', array( $this, 'handle_forget_key' ) );
		add_action( 'admin_post_payoutproof_save_paypal', array( $this, 'handle_save_paypal' ) );
		add_action( 'admin_post_payoutproof_forget_paypal', array( $this, 'handle_forget_paypal' ) );
		add_action( 'admin_post_payoutproof_flush', array( $this, 'handle_flush' ) );

		// The free edition registers no export handler at all, so a POST to it
		// answers WordPress's own 400. The handlers above save this site's own
		// settings or drop a cache; none writes to the gateway or to an order.
		if ( self::paid() ) {
			( new Payoutproof_Export( $this->registry ) )->hooks();
		}
	}

	public function menu(): void {
		add_submenu_page(
			'woocommerce',
			__( 'Payoutproof', 'payoutproof' ),
			__( 'Payoutproof', 'payoutproof' ),
			self::CAP,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	// ------------------------------------------------------------------ render

	public function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'payoutproof' ) );
		}

		// Which tab to draw. No nonce: this reads display state behind the
		// capability check above and changes nothing. Same below for the month
		// selector, the refreshed flag and every notice.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab      = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'payouts';
		$accounts = $this->registry->detect();

		echo '<div class="wrap ll-wrap">';
		echo '<h1>' . esc_html__( 'Payoutproof', 'payoutproof' ) . '</h1>';

		$this->notices();
		$this->tabs( $tab );

		// Tabs that stand on their own without a gateway. Anything else needs
		// one, because there is genuinely nothing to show.
		//
		// The chart of accounts belongs here by design: it is a free feature
		// precisely so a merchant can map their chart before connecting
		// anything, and it is where the export gets explained. Gating it
		// meant offering the tab in the bar and then rendering a different
		// screen when it was clicked, which reads as the plugin being broken.
		$standalone = array( 'connect', 'accounts' );

		if ( ! $accounts && ! in_array( $tab, $standalone, true ) ) {
			$this->render_no_gateway();
		} elseif ( 'connect' === $tab ) {
			$this->render_connection( $accounts );
		} elseif ( 'accounts' === $tab ) {
			$this->render_account_map();
		} elseif ( 'activity' === $tab ) {
			$this->render_activity( $accounts );
		} else {
			$this->render_payouts( $accounts );
		}

		// Under the figures, never above them, and only where there are any.
		if ( ! in_array( $tab, $standalone, true ) ) {
			$this->free_edition_note();
		}

		echo '</div>';
	}

	private function tabs( string $current ): void {
		$tabs = array(
			'payouts'  => __( 'Payouts', 'payoutproof' ),
			'activity' => __( 'Period activity', 'payoutproof' ),
			'accounts' => __( 'Chart of accounts', 'payoutproof' ),
			'connect'  => __( 'Connection', 'payoutproof' ),
		);

		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $slug => $label ) {
			printf(
				'<a href="%s" class="nav-tab%s">%s</a>',
				esc_url( admin_url( 'admin.php?page=' . self::SLUG . '&tab=' . $slug ) ),
				$slug === $current ? ' nav-tab-active' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';
	}

	private function render_no_gateway(): void {
		echo '<div class="notice notice-warning inline"><p><strong>';
		esc_html_e( 'No readable payment gateway found.', 'payoutproof' );
		echo '</strong></p><p>';
		esc_html_e(
			'Payoutproof reads credentials from the Stripe gateway you already have configured, so there is nothing to paste. Activate and configure WooPayments or the WooCommerce Stripe gateway, then reload this page.',
			'payoutproof'
		);
		echo '</p></div>';
	}

	// ----------------------------------------------------------------- payouts

	private function render_payouts( array $accounts ): void {
		$this->render_uncoded_types();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$fresh = isset( $_GET['refreshed'] );
		$since = strtotime( '-90 days' );
		$until = time();

		// Reconcile everything first. A merchant's first question is "is
		// anything wrong?", and that cannot be answered a row at a time.
		$sections = array();
		$totals   = array( 'value' => 0, 'currency' => '', 'count' => 0, 'parked' => 0, 'untaxed' => 0 );

		foreach ( $accounts as $account ) {
			$rec     = new Payoutproof_Reconciler( $account['adapter'], $account['account_id'] );
			$payouts = array_values( $rec->payouts( $since, $until, $fresh ) );

			$entries = array();
			$subtotal = 0;

			foreach ( $payouts as $i => $payout ) {
				$entry     = $rec->reconcile( $payout, $fresh, $payouts[ $i + 1 ] ?? null );
				$entries[] = $entry;
				$subtotal += (int) $entry['amount'];

				++$totals['count'];
				$totals['value']   += (int) $entry['amount'];
				$totals['currency'] = $totals['currency'] ?: $entry['currency'];
				$totals['untaxed'] += (int) ( $entry['tax_unseparated'] ?? 0 );

				if ( ! $entry['ok'] ) {
					++$totals['parked'];
				}
			}

			$sections[] = array(
				'account'  => $account,
				'entries'  => $entries,
				'subtotal' => $subtotal,
			);
		}

		$this->render_summary( $totals );

		foreach ( $sections as $section ) {
			$this->render_gateway_card( $section );
		}

		$this->toolbar();
	}

	/** @param array<string,mixed> $t */
	private function render_summary( array $t ): void {
		$currency = $t['currency'] ?: 'usd';

		echo '<div class="ll-summary">';

		$this->stat(
			__( 'Deposited', 'payoutproof' ),
			Payoutproof_Money::display( (int) $t['value'], $currency ),
			''
		);
		$this->stat(
			__( 'Payouts', 'payoutproof' ),
			(string) $t['count'],
			'',
			__( 'last 90 days', 'payoutproof' )
		);
		$this->stat(
			__( 'Parked', 'payoutproof' ),
			(string) $t['parked'],
			$t['parked'] > 0 ? 'is-bad' : '',
			$t['parked'] > 0
				? __( 'needs attention', 'payoutproof' )
				: __( 'all balanced', 'payoutproof' )
		);

		if ( $t['untaxed'] > 0 ) {
			$this->stat(
				__( 'Tax not separated', 'payoutproof' ),
				(string) $t['untaxed'],
				'',
				_n( 'transaction', 'transactions', $t['untaxed'], 'payoutproof' )
			);
		}

		echo '</div>';
	}

	private function stat( string $label, string $value, string $mod = '', string $note = '' ): void {
		printf(
			'<div class="ll-stat %s"><p class="ll-stat-k">%s</p><p class="ll-stat-v">%s%s</p></div>',
			esc_attr( $mod ),
			esc_html( $label ),
			esc_html( $value ),
			'' !== $note ? '<small>' . esc_html( $note ) . '</small>' : ''
		);
	}

	/** @param array<string,mixed> $section */
	private function render_gateway_card( array $section ): void {
		$account  = $section['account'];
		$entries  = $section['entries'];
		$currency = $entries ? $entries[0]['currency'] : 'usd';

		echo '<div class="ll-card">';

		echo '<div class="ll-card-hd">';
		printf( '<h2>%s</h2>', esc_html( $account['adapter']->label() ) );
		printf(
			'<span class="ll-mode ll-mode-%s">%s</span>',
			esc_attr( $account['mode'] ),
			esc_html( strtoupper( $account['mode'] ) )
		);
		printf( '<span class="ll-acct">%s</span>', esc_html( $account['account_id'] ) );

		if ( $entries ) {
			printf(
				'<span class="ll-card-total">%s <b>%s</b></span>',
				esc_html__( 'Total', 'payoutproof' ),
				esc_html( Payoutproof_Money::display( (int) $section['subtotal'], $currency ) )
			);
		}

		echo '</div>';

		if ( ! $entries ) {
			echo '<p class="ll-empty">' . esc_html__( 'No payouts in the last 90 days.', 'payoutproof' ) . '</p></div>';
			return;
		}

		/*
		 * A grid rather than a table, because the journal is the substance
		 * here and a table cell cannot give it the full width it needs — the
		 * previous version squeezed four accounting columns into 400px and
		 * wrapped the account names. Each payout is its own disclosure: the
		 * summary row shares one grid template so the columns still line up
		 * for scanning, and the panel below it spans the whole card.
		 */
		echo '<div class="ll-list">';

		echo '<div class="ll-head">';
		foreach ( array(
			__( 'Status', 'payoutproof' ),
			__( 'Payout', 'payoutproof' ),
			__( 'Arrives', 'payoutproof' ),
			__( 'Amount', 'payoutproof' ),
			__( 'Journal', 'payoutproof' ),
		) as $i => $h ) {
			printf( '<span class="%s">%s</span>', 3 === $i ? 'll-num' : '', esc_html( $h ) );
		}
		echo '</div>';

		foreach ( $entries as $entry ) {
			if ( ! $entry['ok'] ) {
				$pill  = 'bad';
				$label = __( 'Parked', 'payoutproof' );
			} elseif ( ! empty( $entry['transfer'] ) ) {
				// Informational, not a warning. A transfer is a complete and
				// correct entry; amber would tell the merchant to worry about
				// something that is fine.
				$pill  = 'info';
				$label = __( 'Transfer', 'payoutproof' );
			} else {
				$pill  = 'ok';
				$label = __( 'Balanced', 'payoutproof' );
			}

			echo '<details class="ll-row"><summary>';
			printf( '<span><span class="ll-pill ll-%s">%s</span></span>', esc_attr( $pill ), esc_html( $label ) );
			printf( '<span class="ll-id">%s</span>', esc_html( $entry['payout_id'] ) );
			printf(
				'<span class="ll-when">%s<i>%s</i></span>',
				esc_html( $entry['date'] ),
				esc_html( $this->when_note( $entry['date'] ) )
			);
			printf(
				'<span class="ll-num ll-amt">%s</span>',
				esc_html( Payoutproof_Money::display( (int) $entry['amount'], $entry['currency'] ) )
			);
			printf(
				'<span class="ll-toggle">%s</span>',
				esc_html(
					sprintf(
						/* translators: %d: number of journal lines */
						_n( '%d line', '%d lines', count( $entry['lines'] ), 'payoutproof' ),
						count( $entry['lines'] )
					)
				)
			);
			echo '</summary>';

			$this->journal_panel( $entry );

			echo '</details>';
		}

		echo '</div></div>';
	}

	/**
	 * Arrival dates are often in the future — a payout on a two-day delay is
	 * dated two days out — and a bare future date reads as a mistake unless
	 * it says so.
	 */
	private function when_note( string $date ): string {
		$ts    = (int) strtotime( $date . ' 00:00:00 UTC' );
		$today = (int) strtotime( gmdate( 'Y-m-d' ) . ' 00:00:00 UTC' );
		$days  = (int) round( ( $ts - $today ) / DAY_IN_SECONDS );

		if ( 0 === $days ) {
			$note = __( 'today', 'payoutproof' );
		} elseif ( $days > 0 ) {
			/* translators: %d: number of days */
			$note = sprintf( _n( 'in %d day', 'in %d days', $days, 'payoutproof' ), $days );
		} else {
			/* translators: %d: number of days */
			$note = sprintf( _n( '%d day ago', '%d days ago', abs( $days ), 'payoutproof' ), abs( $days ) );
		}

		return $note;
	}

	/**
	 * Types Stripe sent that Payoutproof does not recognise.
	 *
	 * Each one parks every payout it appears in, so this is not a tidy-up
	 * task — it is the difference between a month that posts and a month that
	 * does not. Shown above the tables because a merchant arriving at a
	 * parked payout needs the fix, not a diagnosis.
	 */
	private function render_uncoded_types(): void {
		$overrides = new Payoutproof_Type_Overrides();
		$base      = require PAYOUTPROOF_PATH . 'includes/reconcile/balance-transaction-map.php';
		$pending   = $overrides->pending( $base );

		if ( ! $pending ) {
			return;
		}

		echo '<div class="notice notice-warning"><p><strong>';
		printf(
			esc_html(
				/* translators: %d: number of unrecognised transaction types */
				_n(
					'%d transaction type is not recognised, and every payout containing it is parked.',
					'%d transaction types are not recognised, and every payout containing them is parked.',
					count( $pending ),
					'payoutproof'
				)
			),
			count( $pending )
		);
		echo '</strong></p><p>';
		esc_html_e(
			'Tell Payoutproof where each belongs and those payouts will post. Nothing is guessed on your behalf — a wrong account is worse than a parked payout.',
			'payoutproof'
		);
		echo '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'payoutproof_code_types' );
		echo '<input type="hidden" name="action" value="payoutproof_code_types">';

		echo '<table class="ll-je ll-je-wide"><thead><tr>';
		echo '<th>' . esc_html__( 'Transaction type', 'payoutproof' ) . '</th>';
		echo '<th>' . esc_html__( 'Post it as', 'payoutproof' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $pending as $type ) {
			echo '<tr><td><code>' . esc_html( $type ) . '</code></td><td>';
			printf( '<select name="types[%s]">', esc_attr( $type ) );
			printf( '<option value="">%s</option>', esc_html__( '— leave parked —', 'payoutproof' ) );

			foreach ( Payoutproof_Type_Overrides::assignable() as $bucket => $label ) {
				printf( '<option value="%s">%s</option>', esc_attr( $bucket ), esc_html( $label ) );
			}

			echo '</select></td></tr>';
		}

		echo '</tbody></table>';
		submit_button( __( 'Code these types', 'payoutproof' ), 'secondary' );
		echo '</form></div>';
	}

	/**
	 * Bucket keys are internal vocabulary. A merchant reading a journal should
	 * see "Processing fees", not PLATFORM — and the friendly names already
	 * exist in the chart of accounts, so there is no reason to show the
	 * constant.
	 */
	private function line_label( array $line ): string {
		$bucket = (string) ( $line['bucket'] ?? '' );
		$meta   = Payoutproof_Account_Map::BUCKETS[ $bucket ] ?? null;

		if ( $meta ) {
			// Fee lines are labelled by the bucket that carried them, so keep
			// that distinction rather than collapsing them into the account.
			return str_contains( (string) $line['account'], ' fees' )
				? $meta[0]
				: $meta[0];
		}

		return (string) $line['account'];
	}

	private function journal_panel( array $entry ): void {
		$map = new Payoutproof_Account_Map();

		echo '<div class="ll-panel">';

		if ( ! empty( $entry['transfer'] ) ) {
			echo '<p class="ll-note">';
			esc_html_e(
				'A manual payout: money you moved out of your balance, rather than the processor settling a set of orders. It posts as a transfer from your clearing account to your bank. The sales, fees and refunds behind it are on the Period activity tab.',
				'payoutproof'
			);
			echo '</p>';
		}

		if ( ! $entry['ok'] ) {
			echo '<div class="notice notice-error inline"><p><strong>';
			esc_html_e( 'Not posted. This payout failed a check:', 'payoutproof' );
			echo '</strong></p><ul>';
			foreach ( $entry['failures'] as $f ) {
				echo '<li><code>' . esc_html( $f ) . '</code></li>';
			}
			echo '</ul></div>';
		}

		$this->journal_table( $entry['lines'], $entry['debits'], $entry['credits'], $entry['currency'], $map );
		$this->tax_notes( $entry, $map );
		$this->orders_table( $entry['orders'] ?? array(), $entry['currency'] );

		echo '</div>';
	}

	/**
	 * What the merchant has to know about the sales tax in one journal: that
	 * its line has nowhere to post, and how much could not be separated.
	 *
	 * @param array<string,mixed> $entry
	 */
	private function tax_notes( array $entry, Payoutproof_Account_Map $map ): void {
		if ( '' === $map->code( 'TAX' ) && in_array( 'TAX', array_column( $entry['lines'], 'bucket' ), true ) ) {
			echo '<div class="notice notice-warning inline ll-tax-code"><p>';
			esc_html_e( 'No account code set for Sales Tax Payable. Set it on the Chart of accounts tab before you post this entry.', 'payoutproof' );

			if ( self::paid() ) {
				echo ' ';
				esc_html_e( 'The CSV export is refused until you do.', 'payoutproof' );
			}

			echo '</p></div>';
		}

		$n = (int) ( $entry['tax_unseparated'] ?? 0 );

		if ( $n > 0 ) {
			echo '<p class="ll-orders-note ll-check ll-tax-note">' . esc_html(
				sprintf(
					/* translators: %d: number of transactions */
					_n(
						'Sales tax not separated on %d transaction. Its whole amount posts to the line it came from. The list below says why.',
						'Sales tax not separated on %d transactions. Their whole amounts post to the lines they came from. The list below says why.',
						$n,
						'payoutproof'
					),
					$n
				)
			) . '</p>';
		}
	}

	/** More rows than this and the page stops being something a person reads. */
	private const MAX_ORDER_ROWS = 500;

	/**
	 * The order behind each sale, refund and dispute, and how it was found.
	 *
	 * @param array<int,array<string,mixed>> $rows From Payoutproof_Reconciler.
	 */
	private function orders_table( array $rows, string $currency ): void {
		if ( ! $rows ) {
			return;
		}

		$matched   = count( array_filter( $rows, static fn( $row ) => null !== $row['order_id'] ) );
		$unchecked = count( array_filter( $rows, static fn( $row ) => ! empty( $row['unchecked'] ) ) );

		$kinds = array(
			'SALES'    => __( 'Sale', 'payoutproof' ),
			'REFUNDS'  => __( 'Refund', 'payoutproof' ),
			'DISPUTES' => __( 'Dispute', 'payoutproof' ),
		);

		$methods = array(
			Payoutproof_Order_Match::VIA_STRIPE_METADATA => __( 'Stripe metadata', 'payoutproof' ),
			Payoutproof_Order_Match::VIA_ORDER_META      => __( 'order record', 'payoutproof' ),
			Payoutproof_Order_Match::VIA_INTENT_LOOKUP   => __( 'PaymentIntent lookup', 'payoutproof' ),
			Payoutproof_Order_Match::VIA_REPORT          => __( 'WooPayments report', 'payoutproof' ),
		);

		echo '<p class="ll-orders-hd">' . esc_html(
			sprintf(
				/* translators: 1: transactions with an order, 2: transactions that should have one */
				__( 'Orders: %1$d of %2$d matched', 'payoutproof' ),
				$matched,
				count( $rows )
			)
		) . '</p>';

		$reasons = array(
			'no_order'        => __( 'no linked order', 'payoutproof' ),
			'unconfirmed'     => __( 'order match not confirmed', 'payoutproof' ),
			'currency'        => __( 'order is in another currency', 'payoutproof' ),
			'amount'          => __( 'charge differs from the order total', 'payoutproof' ),
			'again'           => __( 'another charge already carried this order’s tax', 'payoutproof' ),
			'refunds_differ'  => __( 'refunds of this amount carry different tax', 'payoutproof' ),
			'more_than_order' => __( 'refunds come to more than the order', 'payoutproof' ),
			'dispute'         => __( 'dispute, adjust tax yourself if you reclaim it', 'payoutproof' ),
		);

		echo '<table class="ll-orders"><thead><tr>';
		echo '<th>' . esc_html__( 'Transaction', 'payoutproof' ) . '</th>';
		echo '<th>' . esc_html__( 'Type', 'payoutproof' ) . '</th>';
		echo '<th class="ll-num">' . esc_html__( 'Amount', 'payoutproof' ) . '</th>';
		echo '<th class="ll-num">' . esc_html__( 'Sales tax', 'payoutproof' ) . '</th>';
		echo '<th>' . esc_html__( 'Order', 'payoutproof' ) . '</th>';
		echo '<th>' . esc_html__( 'Matched by', 'payoutproof' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( array_slice( $rows, 0, self::MAX_ORDER_ROWS ) as $row ) {
			echo '<tr>';
			printf( '<td><code>%s</code></td>', esc_html( $row['ref'] ) );
			printf( '<td>%s</td>', esc_html( $kinds[ $row['bucket'] ] ?? $row['bucket'] ) );
			printf( '<td class="ll-num">%s</td>', esc_html( Payoutproof_Money::decimal( (int) $row['amount'], $currency ) ) );

			if ( '' !== $row['tax_reason'] ) {
				/* translators: %s: why the sales tax could not be separated */
				printf( '<td class="ll-num ll-check">%s</td>', esc_html( sprintf( __( 'Not separated: %s', 'payoutproof' ), $reasons[ $row['tax_reason'] ] ?? $row['tax_reason'] ) ) );
			} else {
				printf( '<td class="ll-num">%s</td>', esc_html( Payoutproof_Money::decimal( (int) $row['tax'], $currency ) ) );
			}

			if ( null === $row['order_id'] ) {
				printf( '<td class="ll-orphan">%s</td>', esc_html__( 'no order found', 'payoutproof' ) );
				printf( '<td>%s</td>', ! empty( $row['unchecked'] ) ? esc_html__( 'PaymentIntent not checked', 'payoutproof' ) : '—' );
			} else {
				printf( '<td><a href="%s">#%s</a></td>', esc_url( $row['url'] ), esc_html( $row['number'] ) );

				$method = $methods[ $row['method'] ] ?? $row['method'];

				if ( 'exact' === $row['confidence'] ) {
					/* translators: %s: how the order was found */
					printf( '<td>%s</td>', esc_html( sprintf( __( 'Exact: %s', 'payoutproof' ), $method ) ) );
				} else {
					/* translators: %s: how the order was found */
					printf( '<td class="ll-check">%s</td>', esc_html( sprintf( __( 'Probable: %s, not confirmed. Check the order.', 'payoutproof' ), $method ) ) );
				}
			}

			echo '</tr>';
		}

		echo '</tbody></table>';

		if ( count( $rows ) > self::MAX_ORDER_ROWS ) {
			echo '<p class="ll-orders-note">' . esc_html(
				sprintf(
					/* translators: 1: rows shown, 2: rows in total */
					__( 'Showing the first %1$d of %2$d transactions.', 'payoutproof' ),
					self::MAX_ORDER_ROWS,
					count( $rows )
				)
			) . '</p>';
		}

		if ( $unchecked ) {
			echo '<p class="ll-orders-note">' . esc_html(
				sprintf(
					/* translators: %d: number of transactions */
					_n(
						'%d unmatched transaction was not checked against its Stripe PaymentIntent, because of the lookup limit or because the key cannot read PaymentIntents.',
						'%d unmatched transactions were not checked against their Stripe PaymentIntents, because of the lookup limit or because the key cannot read PaymentIntents.',
						$unchecked,
						'payoutproof'
					),
					$unchecked
				)
			) . '</p>';
		}
	}

	/**
	 * One journal renderer, used by both the payout preview and the period
	 * tab, so the two can never drift apart.
	 *
	 * @param array<int,array<string,mixed>> $lines
	 */
	private function journal_table( array $lines, int $debits, int $credits, string $currency, Payoutproof_Account_Map $map ): void {
		echo '<table class="ll-je"><thead><tr>';
		echo '<th>' . esc_html__( 'Account', 'payoutproof' ) . '</th>';
		echo '<th>' . esc_html__( 'From', 'payoutproof' ) . '</th>';
		echo '<th class="ll-num">' . esc_html__( 'Debit', 'payoutproof' ) . '</th>';
		echo '<th class="ll-num">' . esc_html__( 'Credit', 'payoutproof' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $lines as $line ) {
			$code = $map->code( (string) ( $line['bucket'] ?? '' ) );

			$mark = '';

			if ( '' === $code ) {
				$mark = '<span class="ll-code ll-check">' . esc_html__( 'no account code set', 'payoutproof' ) . '</span>';
			} elseif ( null !== $code ) {
				$mark = '<span class="ll-code">' . esc_html( $code ) . '</span>';
			}

			echo '<tr>';
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $mark is built from escaped parts above.
			printf( '<td>%s%s</td>', esc_html( $this->line_label( $line ) ), $mark );
			printf( '<td><span class="ll-src">%s</span></td>', esc_html( $line['source'] ) );
			printf(
				'<td class="ll-num">%s</td>',
				esc_html( $line['debit'] ? Payoutproof_Money::decimal( (int) $line['debit'], $currency ) : '' )
			);
			printf(
				'<td class="ll-num">%s</td>',
				esc_html( $line['credit'] ? Payoutproof_Money::decimal( (int) $line['credit'], $currency ) : '' )
			);
			echo '</tr>';
		}

		printf(
			'<tr class="ll-total"><td colspan="2">%s</td><td class="ll-num">%s</td><td class="ll-num">%s</td></tr>',
			esc_html( sprintf( /* translators: %s: currency code */ __( 'Totals (%s)', 'payoutproof' ), strtoupper( $currency ) ) ),
			esc_html( Payoutproof_Money::decimal( $debits, $currency ) ),
			esc_html( Payoutproof_Money::decimal( $credits, $currency ) )
		);

		echo '</tbody></table>';
	}

	private function toolbar(): void {
		// A <div>, not a <p>: <form> is not permitted inside a paragraph, so the
		// browser auto-closes it and leaves stray empty <p> elements behind.
		echo '<div class="ll-toolbar">';

		// Gateway-neutral: this page lists every detected gateway, not just Stripe.
		$this->button( 'payoutproof_flush', __( 'Refresh payouts', 'payoutproof' ), 'secondary' );

		if ( self::paid() ) {
			( new Payoutproof_Export( $this->registry ) )->form();
		}

		echo '</div>';
	}

	private function button( string $action, string $label, string $variant, array $extra = array() ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="ll-inline">';
		wp_nonce_field( $action );
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		foreach ( $extra as $k => $v ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
		echo '<button type="submit" class="button button-' . esc_attr( $variant ) . '">' . esc_html( $label ) . '</button>';
		echo '</form>';
	}

	// ---------------------------------------------------------------- period

	/**
	 * A month's activity, booked against the clearing account.
	 *
	 * This is the half of the ledger that manual payouts do not carry. A store
	 * on automatic payouts can ignore this tab entirely — its payouts already
	 * carry their own components — but it is still the right place to see a
	 * whole month in one entry.
	 */
	private function render_activity( array $accounts ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$month = isset( $_GET['month'] ) ? sanitize_text_field( wp_unslash( $_GET['month'] ) ) : gmdate( 'Y-m' );

		if ( ! preg_match( '/^\d{4}-\d{2}$/', $month ) ) {
			$month = gmdate( 'Y-m' );
		}

		$since = (int) strtotime( $month . '-01 00:00:00 UTC' );
		$until = (int) strtotime( $month . '-01 00:00:00 UTC +1 month' ) - 1;
		$map   = new Payoutproof_Account_Map();

		echo '<p class="ll-lede">';
		esc_html_e(
			'Sales, fees and refunds for one month, booked against your clearing account. Pair it with the transfers on the Payouts tab: whatever remains in clearing is money still held by your processor.',
			'payoutproof'
		);
		echo '</p>';

		$this->month_picker( $month );

		foreach ( $accounts as $account ) {
			$rec = new Payoutproof_Reconciler( $account['adapter'], $account['account_id'] );

			/*
			 * One card per currency. An account that sells in one currency and
			 * settles in another — routine on PayPal — keeps two sets of books
			 * in a month, and they are not addable. The currency only enters
			 * the heading when there is more than one, so the ordinary
			 * single-currency store sees exactly what it saw before.
			 */
			$entries = $rec->activities( $since, $until );
			$multi   = count( $entries ) > 1;

			foreach ( $entries as $entry ) {
				/*
				 * A pass-through recedes, but only if it is also fine. A
				 * journal that moved no value still needs a merchant's
				 * attention when it is parked, and muting it because the
				 * total happens to be zero would hide the one thing on this
				 * screen that is asking to be read.
				 *
				 * Muted here means the chrome recedes, not that the figures
				 * dim: the heading loses its weight and the header its fill,
				 * while the journal table underneath stays exactly as legible
				 * as any other. Lowering the contrast of numbers to say "this
				 * is less important" makes them harder to check and no less
				 * important.
				 */
				$quiet = ! empty( $entry['pass_through'] ) && ! empty( $entry['ok'] );

				printf( '<div class="ll-card%s">', $quiet ? ' ll-card--quiet' : '' );
				echo '<div class="ll-card-hd">';
				printf(
					'<h2>%s</h2>',
					esc_html(
						$multi
							? $account['adapter']->label() . ' — ' . strtoupper( (string) $entry['currency'] )
							: $account['adapter']->label()
					)
				);
				printf( '<span class="ll-acct">%s</span>', esc_html( $account['account_id'] ) );

				if ( $quiet ) {
					printf(
						'<span class="ll-quiet-tag">%s</span>',
						esc_html__( 'nothing settled', 'payoutproof' )
					);
				}

				if ( ! empty( $entry['count'] ) ) {
					printf(
						'<span class="ll-card-total">%s</span>',
						esc_html(
							sprintf(
								/* translators: %d: number of balance transactions */
								_n( '%d transaction', '%d transactions', (int) $entry['count'], 'payoutproof' ),
								(int) $entry['count']
							)
						)
					);
				}

				echo '</div>';

				if ( empty( $entry['count'] ) ) {
					echo '<p class="ll-empty">' . esc_html__( 'No activity in this month.', 'payoutproof' ) . '</p></div>';

					continue;
				}

				if ( $quiet ) {
					// Say why it is quiet. A greyed-out card with no
					// explanation reads as broken, and the merchant goes
					// looking for the fault rather than past it.
					echo '<p class="ll-quiet-why">';
					esc_html_e(
						'Every transaction in this currency was converted out, so the month opens and closes at nothing. The entry is correct and still exports; it is shown last because there is nothing in it to reconcile.',
						'payoutproof'
					);
					echo '</p>';
				}

				if ( ! $entry['ok'] ) {
					echo '<div class="notice notice-error inline"><p><strong>';
					esc_html_e( 'This month does not balance and is not safe to post:', 'payoutproof' );
					echo '</strong></p><ul>';

					foreach ( $entry['failures'] as $f ) {
						echo '<li><code>' . esc_html( $f ) . '</code></li>';
					}

					echo '</ul></div>';
				}

				echo '<div style="padding:14px 18px">';
				$this->journal_table( $entry['lines'], $entry['debits'], $entry['credits'], $entry['currency'], $map );
				$this->tax_notes( $entry, $map );
				$this->orders_table( $entry['orders'] ?? array(), $entry['currency'] );
				echo '</div></div>';
			}
		}
	}

	private function month_picker( string $current, ?int $now = null ): void {
		echo '<form method="get" class="ll-months">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">';
		echo '<input type="hidden" name="tab" value="activity">';
		echo '<label for="ll-month" class="screen-reader-text">' . esc_html__( 'Month', 'payoutproof' ) . '</label>';
		echo '<select name="month" id="ll-month">';

		foreach ( Payoutproof_Months::recent( 12, $now ) as $m ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $m ),
				selected( $m, $current, false ),
				esc_html( gmdate( 'F Y', (int) strtotime( $m . '-01' ) ) )
			);
		}

		echo '</select> ';
		submit_button( __( 'Show', 'payoutproof' ), 'secondary', '', false );
		echo '</form>';
	}

	// ---------------------------------------------------------- chart mapping

	private function render_account_map(): void {
		$map = new Payoutproof_Account_Map();

		echo '<p class="ll-lede">';
		esc_html_e(
			'Where each kind of money posts in your chart. These start as a common chart — check every one against your own before posting anything, because a wrong code imports cleanly and lands the money in the wrong account.',
			'payoutproof'
		);
		echo '</p>';

		if ( self::paid() && ! $map->is_configured() ) {
			echo '<div class="notice notice-warning inline"><p>';
			esc_html_e( 'Not reviewed yet. Export stays disabled until you save this form.', 'payoutproof' );
			echo '</p></div>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'payoutproof_save_map' );
		echo '<input type="hidden" name="action" value="payoutproof_save_map">';

		// A compact grid rather than WordPress's form-table, which spends
		// ~70px of height per row and turns eleven accounts into a page that
		// has to be scrolled to be compared.
		echo '<div class="ll-card"><div class="ll-chart">';
		echo '<div class="ll-chart-hd"><span>' . esc_html__( 'Money of this kind', 'payoutproof' ) . '</span>';
		echo '<span>' . esc_html__( 'Posts to code', 'payoutproof' ) . '</span>';
		echo '<span>' . esc_html__( 'Normal balance', 'payoutproof' ) . '</span></div>';

		foreach ( Payoutproof_Account_Map::BUCKETS as $bucket => $meta ) {
			printf(
				'<div class="ll-chart-row">
					<label for="ll-%1$s">%2$s</label>
					<input name="map[%1$s]" id="ll-%1$s" type="text" value="%3$s" inputmode="numeric" autocomplete="off">
					<span class="ll-bal ll-bal-%4$s">%5$s</span>
				</div>',
				esc_attr( $bucket ),
				esc_html( $meta[0] ),
				esc_attr( (string) $map->code( $bucket ) ),
				esc_attr( $meta[2] ),
				esc_html( 'debit' === $meta[2] ? __( 'Debit', 'payoutproof' ) : __( 'Credit', 'payoutproof' ) )
			);
		}

		echo '</div></div>';
		submit_button( __( 'Save chart', 'payoutproof' ) );
		echo '</form>';
	}

	// ------------------------------------------------------------ connection

	/**
	 * One detected account.
	 *
	 * @param array{adapter:Payoutproof_Credential_Adapter,account_id:string,mode:string,superseded:array<int,string>} $a
	 */
	private function connection_row( array $a ): void {
		printf(
			'<div class="ll-chart-row"><label>%s</label><span class="ll-acct">%s</span><span class="ll-mode ll-mode-%s">%s</span></div>',
			esc_html( $a['adapter']->label() ),
			esc_html( $a['account_id'] ),
			esc_attr( $a['mode'] ),
			esc_html( strtoupper( $a['mode'] ) )
		);

		// The same account was reachable another way. Say so rather than
		// silently picking one: a merchant who set up two routes and sees
		// only one listed reasonably concludes the other is broken.
		if ( ! empty( $a['superseded'] ) ) {
			printf(
				'<p class="ll-conn-note">%s</p>',
				esc_html(
					sprintf(
						/* translators: %s: comma-separated list of other gateway names */
						__( 'Also found in %s. Reconciled once, from the source above.', 'payoutproof' ),
						implode( ', ', $a['superseded'] )
					)
				)
			);
		}
	}

	/**
	 * Gateways that are installed and connected but cannot be read.
	 *
	 * Two of these are real and neither is the merchant's mistake, so
	 * silence is the wrong answer — it reads as "Payoutproof does not support
	 * my gateway" when the truth is one checkbox away.
	 */
	private function render_unusable_gateways(): void {
		$notes = array();

		if ( in_array( 'woo-paypal-gateway/woo-paypal-gateway.php', (array) get_option( 'active_plugins', array() ), true ) ) {
			$notes[] = __( 'PayPal for WooCommerce is installed, but it stores no API credentials at all — only button and display settings — so there is nothing for Payoutproof to read. Enter a PayPal client ID and secret below to reconcile that account.', 'payoutproof' );
		}

		if ( in_array( 'no_transaction_search', $this->probe_failures, true ) ) {
			$notes[] = __( 'A PayPal credential was found and it works, but it cannot read transaction history: Transaction Search is not enabled on that app. Tick it in your PayPal developer dashboard under Apps and Credentials — it is off by default, and PayPal caches tokens for about nine hours, so allow that long before it takes effect. Or enter a developer app pair below.', 'payoutproof' );
		}

		if ( ! $notes ) {
			return;
		}

		echo '<div class="ll-card"><div class="ll-card-hd"><h2>' . esc_html__( 'Found, but not usable yet', 'payoutproof' ) . '</h2></div><div style="padding:16px 18px">';
		foreach ( $notes as $note ) {
			echo '<p class="description">' . wp_kses( $note, array() ) . '</p>';
		}
		echo '</div></div>';
	}

	private function render_connection( array $accounts ): void {
		$manual = Payoutproof_Manual_Stripe_Adapter::is_configured();

		echo '<p class="ll-lede">';
		esc_html_e(
			'Payoutproof normally reads the credentials your payment gateway already holds, so there is nothing to enter. You only need this tab if it cannot — a gateway it has no adapter for, a gateway you have since removed but still need reconciled, or if you would rather it used a restricted read-only key than the one your checkout runs on.',
			'payoutproof'
		);
		echo '</p>';

		/*
		 * Split by where the credential came from, not lumped together.
		 * detect() returns manual adapters alongside detected ones — they
		 * are all just working credentials to the registry — so a key the
		 * merchant typed was being listed under "Detected automatically",
		 * which is the one thing it certainly was not.
		 */
		$found = array();
		$typed = array();

		foreach ( $accounts as $a ) {
			if ( '' === $a['adapter']->plugin_basename() ) {
				$typed[] = $a;
			} else {
				$found[] = $a;
			}
		}

		echo '<div class="ll-card"><div class="ll-card-hd"><h2>' . esc_html__( 'Found on this site', 'payoutproof' ) . '</h2></div>';

		if ( ! $found && ! $typed ) {
			echo '<p class="ll-empty">' . esc_html__( 'No payment gateway detected. If yours is installed and connected, enter its credentials below.', 'payoutproof' ) . '</p>';
		} elseif ( ! $found ) {
			// A gateway may well have been detected and then superseded by a
			// key the merchant typed for the same account. Saying "nothing
			// detected" there contradicts the note printed two lines later.
			$superseded = array();

			foreach ( $typed as $a ) {
				$superseded = array_merge( $superseded, $a['superseded'] );
			}

			echo '<p class="ll-empty">' . esc_html(
				$superseded
					? sprintf(
						/* translators: %s: comma-separated list of gateway names */
						__( '%s was detected, but the key you entered below is used instead.', 'payoutproof' ),
						implode( ', ', $superseded )
					)
					: __( 'Nothing detected automatically — the credentials below are the ones you entered.', 'payoutproof' )
			) . '</p>';
		} else {
			echo '<div class="ll-chart ll-conn">';
			foreach ( $found as $a ) {
				$this->connection_row( $a );
			}
			echo '</div>';
		}
		echo '</div>';

		if ( $typed ) {
			echo '<div class="ll-card"><div class="ll-card-hd"><h2>' . esc_html__( 'Entered by hand', 'payoutproof' ) . '</h2></div>';
			echo '<div class="ll-chart ll-conn">';
			foreach ( $typed as $a ) {
				$this->connection_row( $a );
			}
			echo '</div></div>';
		}

		$this->render_unusable_gateways();

		echo '<div class="ll-card"><div class="ll-card-hd"><h2>' . esc_html__( 'Enter a Stripe key yourself', 'payoutproof' ) . '</h2></div><div style="padding:16px 18px">';

		if ( $manual ) {
			printf(
				'<p class="ll-keyrow"><code>%s</code> <span class="ll-pill ll-ok">%s</span></p>',
				esc_html( Payoutproof_Manual_Stripe_Adapter::masked() ),
				esc_html__( 'In use', 'payoutproof' )
			);
			echo '<p class="description">' . esc_html__( 'A key entered here takes precedence over anything detected automatically.', 'payoutproof' ) . '</p>';

			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:12px">';
			wp_nonce_field( 'payoutproof_forget_key' );
			echo '<input type="hidden" name="action" value="payoutproof_forget_key">';
			submit_button( __( 'Remove this key', 'payoutproof' ), 'delete', 'submit', false );
			echo '</form>';
		} else {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'payoutproof_save_key' );
			echo '<input type="hidden" name="action" value="payoutproof_save_key">';
			echo '<p><input type="password" name="stripe_key" class="regular-text" autocomplete="off" spellcheck="false" placeholder="rk_live_… or sk_live_…" style="font-family:ui-monospace,monospace"></p>';
			echo '<p class="description">';
			esc_html_e( 'A restricted key is recommended. Payoutproof needs read access to Balance, Payouts, Balance transactions and Charges, so a restricted key cannot move money even if it leaked. Read access to PaymentIntents is optional: it lets a few more orders be matched.', 'payoutproof' );
			echo '</p>';
			echo '<p class="description">';
			esc_html_e( 'The key is checked against Stripe before it is saved, so a typo fails here rather than at your next reconciliation.', 'payoutproof' );
			echo '</p>';
			submit_button( __( 'Verify and save', 'payoutproof' ) );
			echo '</form>';
		}

		echo '</div></div>';

		// ------------------------------------------------------------ PayPal

		$paypal = Payoutproof_Manual_PayPal_Adapter::is_configured();

		echo '<div class="ll-card"><div class="ll-card-hd"><h2>' . esc_html__( 'Connect PayPal', 'payoutproof' ) . '</h2></div><div style="padding:16px 18px">';

		if ( $paypal ) {
			$mode = Payoutproof_Manual_PayPal_Adapter::stored_mode();

			printf(
				'<p class="ll-keyrow"><code>%s</code> <span class="ll-mode ll-mode-%s">%s</span> <span class="ll-pill ll-ok">%s</span></p>',
				esc_html( Payoutproof_Manual_PayPal_Adapter::masked() ),
				'sandbox' === $mode ? 'test' : 'live',
				esc_html( 'sandbox' === $mode ? __( 'SANDBOX', 'payoutproof' ) : __( 'LIVE', 'payoutproof' ) ),
				esc_html__( 'In use', 'payoutproof' )
			);

			echo '<p class="description">';
			esc_html_e( 'PayPal has no payouts to reconcile — funds sit in your balance until you withdraw them — so it is booked by period on the Period activity tab, one journal per currency.', 'payoutproof' );
			echo '</p>';

			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:12px">';
			wp_nonce_field( 'payoutproof_forget_paypal' );
			echo '<input type="hidden" name="action" value="payoutproof_forget_paypal">';
			submit_button( __( 'Disconnect PayPal', 'payoutproof' ), 'delete', 'submit', false );
			echo '</form>';
		} else {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'payoutproof_save_paypal' );
			echo '<input type="hidden" name="action" value="payoutproof_save_paypal">';

			echo '<table class="form-table" role="presentation"><tbody>';

			printf(
				'<tr><th scope="row"><label for="ll-pp-id">%s</label></th><td>'
				. '<input type="text" id="ll-pp-id" name="paypal_client_id" class="regular-text" autocomplete="off" spellcheck="false" style="font-family:ui-monospace,monospace"></td></tr>',
				esc_html__( 'Client ID', 'payoutproof' )
			);

			printf(
				'<tr><th scope="row"><label for="ll-pp-secret">%s</label></th><td>'
				. '<input type="password" id="ll-pp-secret" name="paypal_secret" class="regular-text" autocomplete="off" spellcheck="false" style="font-family:ui-monospace,monospace"></td></tr>',
				esc_html__( 'Secret', 'payoutproof' )
			);

			/*
			 * Asked, not sniffed. A Stripe key says sk_live_ or sk_test_ in
			 * its first characters; a PayPal client id carries no mark of its
			 * environment at all, so the only way to know is to try it
			 * against the one the merchant names.
			 */
			printf(
				'<tr><th scope="row">%s</th><td><fieldset>'
				. '<label><input type="radio" name="paypal_mode" value="live" checked> %s</label><br>'
				. '<label><input type="radio" name="paypal_mode" value="sandbox"> %s</label>'
				. '</fieldset></td></tr>',
				esc_html__( 'Environment', 'payoutproof' ),
				esc_html__( 'Live', 'payoutproof' ),
				esc_html__( 'Sandbox', 'payoutproof' )
			);

			echo '</tbody></table>';

			echo '<p class="description">';
			esc_html_e( 'From your PayPal developer dashboard, under Apps & Credentials. The app needs the Transaction Search feature ticked — it is off by default, and without it PayPal answers every request with an authorization error that reads like a wrong password.', 'payoutproof' );
			echo '</p>';

			echo '<p class="description">';
			esc_html_e( 'The pair is exchanged for a token before it is saved, so a mistyped character fails here rather than at your next month end.', 'payoutproof' );
			echo '</p>';

			submit_button( __( 'Verify and save', 'payoutproof' ) );
			echo '</form>';
		}

		echo '</div></div>';
	}

	// -------------------------------------------------------------- handlers

	/*
	 * Every handler below opens with authorize(), which calls
	 * current_user_can() and then check_admin_referer() — so each one IS nonce
	 * checked, on the action its form declared. The sniff cannot follow the
	 * check through a helper and flags each $_POST read, so it is disabled for
	 * this block only and re-enabled immediately after. Anything added below
	 * that does not call authorize() first loses the protection silently, so
	 * authorize() is the first line of every one of them.
	 */
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- authorize() calls check_admin_referer().

	public function handle_save_map(): void {
		$this->authorize( 'payoutproof_save_map' );

		$codes = isset( $_POST['map'] ) && is_array( $_POST['map'] )
			? array_map( 'sanitize_text_field', wp_unslash( $_POST['map'] ) )
			: array();

		( new Payoutproof_Account_Map() )->save( $codes );

		$this->back( 'accounts', 'saved' );
	}

	public function handle_code_types(): void {
		$this->authorize( 'payoutproof_code_types' );

		$raw = isset( $_POST['types'] ) && is_array( $_POST['types'] )
			? array_map( 'sanitize_text_field', wp_unslash( $_POST['types'] ) )
			: array();

		// An empty choice means "leave parked", which is a legitimate answer
		// and must not be stored as a coding decision.
		$chosen = array_filter( $raw, static fn( $v ) => '' !== $v );

		if ( $chosen ) {
			( new Payoutproof_Type_Overrides() )->save( $chosen );

			// Cached results were computed under the old map.
			foreach ( $this->registry->detect() as $account ) {
				( new Payoutproof_Reconciler( $account['adapter'], $account['account_id'] ) )->flush();
			}
		}

		$this->back( 'payouts', 'coded' );
	}

	public function handle_save_key(): void {
		$this->authorize( 'payoutproof_save_key' );

		// Never trust it to the log, the error string, or a redirect parameter.
		// sanitize_text_field() also trims; a Stripe key is alphanumerics and
		// underscores, so it cannot damage a real one, and a value it does
		// change fails verification against Stripe rather than being stored.
		$key = isset( $_POST['stripe_key'] ) ? sanitize_text_field( wp_unslash( $_POST['stripe_key'] ) ) : '';

		$result = Payoutproof_Manual_Stripe_Adapter::store( $key );
		unset( $key );

		if ( empty( $result['ok'] ) ) {
			set_transient( 'payoutproof_key_error', (string) ( $result['error'] ?? 'unknown' ), 60 );
			$this->back( 'connect', 'keyfail' );
		}

		foreach ( $this->registry->detect() as $account ) {
			( new Payoutproof_Reconciler( $account['adapter'], $account['account_id'] ) )->flush();
		}

		$this->back( 'connect', 'keyok' );
	}

	public function handle_forget_key(): void {
		$this->authorize( 'payoutproof_forget_key' );
		Payoutproof_Manual_Stripe_Adapter::forget();
		$this->back( 'connect', 'keygone' );
	}

	public function handle_save_paypal(): void {
		$this->authorize( 'payoutproof_save_paypal' );

		// Never to the log, the error string, or a redirect parameter.
		//
		// sanitize_text_field() on a credential is a no-op for every value
		// PayPal actually issues — they are alphanumerics, hyphens and
		// underscores — and anything it does alter fails the live exchange
		// below rather than being stored.
		$id     = isset( $_POST['paypal_client_id'] ) ? sanitize_text_field( wp_unslash( $_POST['paypal_client_id'] ) ) : '';
		$secret = isset( $_POST['paypal_secret'] ) ? sanitize_text_field( wp_unslash( $_POST['paypal_secret'] ) ) : '';
		$mode   = isset( $_POST['paypal_mode'] ) && 'sandbox' === $_POST['paypal_mode'] ? 'sandbox' : 'live';

		$result = Payoutproof_Manual_PayPal_Adapter::store( $id, $secret, $mode );

		unset( $id, $secret );

		if ( empty( $result['ok'] ) ) {
			set_transient( 'payoutproof_key_error', (string) ( $result['error'] ?? 'unknown' ), 60 );
			$this->back( 'connect', 'keyfail' );
		}

		// A new account's books are not the cached ones.
		foreach ( $this->registry->detect() as $account ) {
			( new Payoutproof_Reconciler( $account['adapter'], $account['account_id'] ) )->flush();
		}

		$this->back( 'connect', 'keyok' );
	}

	public function handle_forget_paypal(): void {
		$this->authorize( 'payoutproof_forget_paypal' );
		Payoutproof_Manual_PayPal_Adapter::forget();
		$this->back( 'connect', 'keygone' );
	}

	public function handle_flush(): void {
		$this->authorize( 'payoutproof_flush' );

		foreach ( $this->registry->detect() as $account ) {
			( new Payoutproof_Reconciler( $account['adapter'], $account['account_id'] ) )->flush();
		}

		$this->back( 'payouts', 'refreshed' );
	}

	// phpcs:enable WordPress.Security.NonceVerification.Missing

	private function authorize( string $action ): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'payoutproof' ) );
		}

		check_admin_referer( $action );
	}

	private function back( string $tab, string $flag ): void {
		wp_safe_redirect(
			add_query_arg(
				array( 'page' => self::SLUG, 'tab' => $tab, $flag => '1' ),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	private function notices(): void {
		// Flags this plugin put on its own redirect, read only to decide which
		// success message to print. Nothing here acts on them.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['saved'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . (
				self::paid()
					? esc_html__( 'Chart saved. Export is now available.', 'payoutproof' )
					: esc_html__( 'Chart saved.', 'payoutproof' )
			) . '</p></div>';
		}
		if ( isset( $_GET['keyok'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Key verified with Stripe and saved.', 'payoutproof' ) . '</p></div>';
		}
		if ( isset( $_GET['keygone'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Key removed. Payoutproof is back to reading your gateway.', 'payoutproof' ) . '</p></div>';
		}
		if ( isset( $_GET['keyfail'] ) ) {
			$msg = get_transient( 'payoutproof_key_error' );
			delete_transient( 'payoutproof_key_error' );
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $msg ?: __( 'That key could not be verified.', 'payoutproof' ) ) . '</p></div>';
		}
		if ( isset( $_GET['coded'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Types coded. Affected payouts have been recalculated.', 'payoutproof' ) . '</p></div>';
		}
		if ( isset( $_GET['refreshed'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Reloaded from your payment provider.', 'payoutproof' ) . '</p></div>';
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
	}

	// ----------------------------------------------------------------- edition

	/**
	 * The paid edition, actually present: the licence or trial, and the paid
	 * code in this build. Both, because a build that arrived without premium/
	 * would otherwise reach a class that is not there.
	 */
	private static function paid(): bool {
		return function_exists( 'payoutproof_is_premium' )
			&& payoutproof_is_premium()
			&& class_exists( 'Payoutproof_Export' );
	}

	/**
	 * One line under the figures in the free edition: what the paid edition
	 * adds, and the trial. Not a disabled control and not a nag on every row.
	 */
	private function free_edition_note(): void {
		if ( self::paid() ) {
			return;
		}

		echo '<p class="ll-upsell">';
		echo esc_html__( 'Free edition: every payout reconciled, the journal entry behind it, the order each sale came from and the period activity. The paid edition exports a month as journal and audit CSV files, adds the wp payoutproof commands, and repairs orders that lost their payment link.', 'payoutproof' );
		echo ' ';
		$this->upgrade_links();
		echo '</p>';
	}

	/** Trial and upgrade links, or nothing when Freemius is not loaded. */
	private function upgrade_links(): void {
		$fs = function_exists( 'payoutproof_fs' ) ? payoutproof_fs() : null;

		if ( ! $fs ) {
			return;
		}

		if ( ! $fs->is_trial_utilized() ) {
			printf(
				'<a href="%s">%s</a> · ',
				esc_url( $fs->get_trial_url() ),
				esc_html__( 'Try it free for 14 days', 'payoutproof' )
			);
		}

		printf(
			'<a href="%s">%s</a>',
			esc_url( $fs->get_upgrade_url() ),
			esc_html__( 'See plans', 'payoutproof' )
		);
	}

	/**
	 * Deliberately light and low-contrast-but-legible.
	 *
	 * This screen is read for a long time by someone checking numbers, so the
	 * palette stays soft: warm-grey surfaces rather than pure white, ink at
	 * #1f2933 rather than black, and semantic colour reserved for state. The
	 * page sits inside wp-admin, so it borrows its spacing rhythm rather than
	 * fighting it.
	 */
	public function enqueue( string $hook ): void {
		// Only our own screen. add_submenu_page() returns the hook suffix, and
		// a stylesheet on every admin page is a stylesheet on every admin page.
		if ( ! str_ends_with( $hook, '_page_' . self::SLUG ) ) {
			return;
		}

		wp_enqueue_style(
			'payoutproof-admin',
			plugins_url( 'assets/admin.css', PAYOUTPROOF_FILE ),
			array(),
			PAYOUTPROOF_VERSION
		);
	}
}
