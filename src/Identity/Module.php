<?php
/**
 * Composition root of shopper identity: fields, linking, My Account, webhooks and privacy.
 *
 * @package Pixalink\Loyalty
 */

declare( strict_types=1 );

namespace Pixalink\Loyalty\Identity;

use Pixalink\Loyalty\Account\AccountView;
use Pixalink\Loyalty\Account\DashboardCard;
use Pixalink\Loyalty\Account\LoyaltyEndpoint;
use Pixalink\Loyalty\Account\PortalHandoff;
use Pixalink\Loyalty\Account\QrService;
use Pixalink\Loyalty\Account\SummaryService;
use Pixalink\Loyalty\Api\Client;
use Pixalink\Loyalty\Api\Credentials;
use Pixalink\Loyalty\Api\Resources\Connect;
use Pixalink\Loyalty\Api\Resources\Customers;
use Pixalink\Loyalty\Api\Resources\Oauth;
use Pixalink\Loyalty\Connect\Connection;
use Pixalink\Loyalty\Events\EventQueue;
use Pixalink\Loyalty\Events\Event;
use Pixalink\Loyalty\Fields\AccountFields;
use Pixalink\Loyalty\Fields\BillingPhoneSync;
use Pixalink\Loyalty\Fields\CheckoutFields;
use Pixalink\Loyalty\Fields\ConsentText;
use Pixalink\Loyalty\Fields\OrderIdentity;
use Pixalink\Loyalty\Fields\PhoneCountries;
use Pixalink\Loyalty\Fields\PhoneNormalizer;
use Pixalink\Loyalty\Fields\PhoneNumber;
use Pixalink\Loyalty\Oauth\AuthorizationRequest;
use Pixalink\Loyalty\Oauth\CallbackHandler;
use Pixalink\Loyalty\Oauth\ClientCredentials;
use Pixalink\Loyalty\Orders\OrderPayloadBuilder;
use Pixalink\Loyalty\Privacy\Eraser;
use Pixalink\Loyalty\Privacy\Exporter;
use Pixalink\Loyalty\Privacy\PolicyText;
use Pixalink\Loyalty\Support\Crypto;
use Pixalink\Loyalty\Support\Logger;
use Pixalink\Loyalty\Support\Options;
use Pixalink\Loyalty\Support\RateLimiter;
use Pixalink\Loyalty\Webhooks\InboundController;

defined( 'ABSPATH' ) || exit;

/**
 * Builds and registers the W2 services and exposes the shopper context other units (W3 redemption) read.
 */
final class Module {

	/**
	 * Query parameter of the link that confirms moving a guest membership to the account; carries the nonce.
	 */
	public const CONFIRM_GUEST_LINK_PARAM = 'pixalink_link_membership';

	/**
	 * Transient prefix of a guest membership waiting for the account holder to confirm (suffix: user id).
	 */
	private const GUEST_LINK_TRANSIENT = 'pixalink_loyalty_guest_link_';

	/**
	 * Outlet credentials.
	 *
	 * @var Credentials
	 */
	private Credentials $credentials;

	/**
	 * Option storage.
	 *
	 * @var Options
	 */
	private Options $options;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private Logger $logger;

	/**
	 * Guest links.
	 *
	 * @var GuestLinkStore
	 */
	private GuestLinkStore $guests;

	/**
	 * Phone countries.
	 *
	 * @var PhoneCountries
	 */
	private PhoneCountries $countries;

	/**
	 * Phone normaliser.
	 *
	 * @var PhoneNormalizer
	 */
	private PhoneNormalizer $normalizer;

	/**
	 * Linker.
	 *
	 * @var CustomerLinker
	 */
	private CustomerLinker $linker;

	/**
	 * Summaries.
	 *
	 * @var SummaryService
	 */
	private SummaryService $summaries;

	/**
	 * Records customer.upserted events.
	 *
	 * @var CustomerEvents
	 */
	private CustomerEvents $events;

	/**
	 * Billing phone sync.
	 *
	 * @var BillingPhoneSync
	 */
	private BillingPhoneSync $sync;

	/**
	 * Consent wording.
	 *
	 * @var ConsentText
	 */
	private ConsentText $consent_text;

	/**
	 * Signed-in portal links.
	 *
	 * @var PortalHandoff
	 */
	private PortalHandoff $handoff;

	/**
	 * Connection state (store paused by Pixalink).
	 *
	 * @var Connection
	 */
	private Connection $connection;

	/**
	 * The store's OAuth client (member portal sign-in).
	 *
	 * @var ClientCredentials
	 */
	private ClientCredentials $oauth_client;

	/**
	 * OAuth requests kept in the shopper's browser.
	 *
	 * @var AuthorizationRequest
	 */
	private AuthorizationRequest $oauth_requests;

	/**
	 * The member portal's OAuth callback.
	 *
	 * @var CallbackHandler
	 */
	private CallbackHandler $oauth_callback;

	/**
	 * Whether register() already ran.
	 *
	 * @var bool
	 */
	private bool $registered = false;

	/**
	 * Constructor.
	 *
	 * @param Client      $client      API client.
	 * @param Credentials $credentials Outlet credentials.
	 * @param Options     $options     Option storage.
	 * @param Logger      $logger      Logger.
	 * @param EventQueue  $queue       Outbox writer.
	 */
	public function __construct( Client $client, Credentials $credentials, Options $options, Logger $logger, EventQueue $queue ) {
		$this->credentials  = $credentials;
		$this->options      = $options;
		$this->logger       = $logger;
		$this->guests       = new GuestLinkStore();
		$this->countries    = new PhoneCountries( PhoneCountries::data() );
		$this->normalizer   = new PhoneNormalizer( PhoneCountries::data() );
		$this->consent_text = new ConsentText( $options );
		$this->sync         = new BillingPhoneSync();

		$customers        = new Customers( $client );
		$this->linker     = new CustomerLinker( $customers, new PendingLinks(), $this->guests, $logger );
		$this->summaries  = new SummaryService( $customers, $logger );
		$this->events     = new CustomerEvents( $queue, $credentials, new CustomerPayloadBuilder( new OrderPayloadBuilder() ) );
		$this->connection = new Connection( $options );
		$this->handoff    = new PortalHandoff( $customers, $this->summaries, $options, $this->connection, $this->guests, $logger );

		$crypto               = new Crypto();
		$this->oauth_client   = new ClientCredentials( new Connect( $client ), $options, $crypto, $logger );
		$this->oauth_requests = new AuthorizationRequest( $crypto );
		$this->oauth_callback = new CallbackHandler(
			$this->linker,
			$credentials,
			$this->oauth_client,
			new Oauth( $client ),
			$this->oauth_requests,
			new MemberLanding( $this->linker, $this->guests, $this->normalizer, $logger, $options ),
			$options,
			$logger
		);
	}

	/**
	 * Register every hook of the unit (idempotent).
	 *
	 * @return void
	 */
	public function register(): void {
		if ( $this->registered ) {
			return;
		}
		$this->registered = true;

		( new CheckoutFields( $this->options, $this->countries, $this->normalizer, $this->consent_text, new OrderIdentity( $this->events, $this->sync ), $this->guests ) )->register();
		( new AccountFields( $this->options, $this->countries, $this->normalizer, $this->consent_text, $this->sync, $this->events ) )->register();

		$this->oauth_client->register();
		$this->oauth_callback->register();

		$sign_in_state = new SignInState();
		$sign_in       = new PortalSignIn( $this->options, $this->credentials, $sign_in_state, null, null, $this->oauth_client, $this->oauth_requests );
		$view          = new AccountView( $this->summaries, new QrService(), $this->options, $this->countries, $this->normalizer, $this->linker, $this->guests, $this->handoff, $this->connection, $sign_in );
		$endpoint      = new LoyaltyEndpoint( $this->options, $view );
		$endpoint->register();
		( new DashboardCard( $endpoint, $this->summaries, $this->options, $this->credentials, $this->guests, $this->logger, $this->handoff, $this->connection, $sign_in ) )->register();
		$this->handoff->register();

		( new RestController( $this->linker, $this->summaries, $this->normalizer, new RateLimiter(), $this->guests ) )->register();
		( new SsoLanding( $this->linker, $this->credentials, $this->guests, $this->normalizer, $this->logger, $this->options, $sign_in_state ) )->register();
		$sign_in->register();
		( new InboundController( $this->credentials, $this->summaries, $this->logger ) )->register();

		( new Exporter() )->register();
		( new Eraser() )->register();
		( new PolicyText() )->register();

		add_action( 'pixalink_loyalty_shopper_verified', array( $this, 'on_shopper_verified' ), 10, 3 );
		add_action( 'pixalink_loyalty_event_delivered', array( $this, 'on_event_delivered' ), 20, 1 );
		add_action( 'wp_login', array( $this, 'on_login' ), 20, 2 );
		add_action( 'template_redirect', array( $this, 'on_template_redirect' ), 1 );
	}

	/**
	 * The shopper on the current request (W3 reads this through {@see ShopperContextInterface}).
	 *
	 * @return ShopperContext
	 */
	public function shopper(): ShopperContext {
		return ShopperContext::current( $this->guests );
	}

	/**
	 * The shopper context long-lived services hold: resolves {@see Module::shopper()} again on every question.
	 *
	 * @return CurrentShopper
	 */
	public function current_shopper(): CurrentShopper {
		return new CurrentShopper( $this->guests );
	}

	/**
	 * Linker (OTP and portal tickets).
	 *
	 * @return CustomerLinker
	 */
	public function linker(): CustomerLinker {
		return $this->linker;
	}

	/**
	 * The member portal's OAuth callback.
	 *
	 * @return CallbackHandler
	 */
	public function oauth_callback(): CallbackHandler {
		return $this->oauth_callback;
	}

	/**
	 * Signed-in portal links.
	 *
	 * @return PortalHandoff
	 */
	public function handoff(): PortalHandoff {
		return $this->handoff;
	}

	/**
	 * Summaries.
	 *
	 * @return SummaryService
	 */
	public function summaries(): SummaryService {
		return $this->summaries;
	}

	/**
	 * Phone normaliser.
	 *
	 * @return PhoneNormalizer
	 */
	public function normalizer(): PhoneNormalizer {
		return $this->normalizer;
	}

	/**
	 * Guest links.
	 *
	 * @return GuestLinkStore
	 */
	public function guests(): GuestLinkStore {
		return $this->guests;
	}

	/**
	 * `pixalink_loyalty_shopper_verified` callback: fresh summary, billing phone, customer.upserted.
	 *
	 * @param mixed $link       Verified link.
	 * @param mixed $user_id    User id (0 for guests).
	 * @param mixed $session_id Session id.
	 * @return void
	 */
	public function on_shopper_verified( $link, $user_id = 0, $session_id = '' ): void {
		unset( $session_id );
		$user_id = is_numeric( $user_id ) ? (int) $user_id : 0;
		if ( ! $link instanceof Link || $user_id < 1 ) {
			return;
		}

		$this->summaries->bust( $user_id );
		if ( '' !== $link->phone_country ) {
			$this->sync->user( $user_id, new PhoneNumber( $link->phone_e164, $link->phone_country, '' ), null );
		}
		$this->events->user_changed( $user_id );
	}

	/**
	 * `pixalink_loyalty_event_delivered` callback: an order event changed the balance, so drop the cached summary.
	 *
	 * @param mixed $event Delivered event.
	 * @return void
	 */
	public function on_event_delivered( $event ): void {
		if ( ! $event instanceof Event || ! $event->is_for_order() ) {
			return;
		}

		$order = wc_get_order( $event->object_id );
		if ( $order instanceof \WC_Order && $order->get_customer_id() > 0 ) {
			$this->summaries->bust( (int) $order->get_customer_id() );
		}
	}

	/**
	 * `wp_login` callback: a membership verified as a guest in this browser session waits for the account holder to
	 * confirm it ({@see Module::on_template_redirect()}); it is never moved silently. The browser may hold a membership
	 * someone else planted there, and once linked, whoever holds that membership can sign in to the account from the
	 * member portal. Staff accounts are never offered one.
	 *
	 * @param mixed $user_login Login name.
	 * @param mixed $user       User.
	 * @return void
	 */
	public function on_login( $user_login, $user = null ): void {
		unset( $user_login );
		if ( ! $user instanceof \WP_User || UserMeta::is_verified( (int) $user->ID ) ) {
			return;
		}

		$session_id = ShopperContext::current_session_id();
		$link       = $this->guests->get( $session_id );
		if ( null === $link ) {
			return;
		}

		$this->guests->forget( $session_id );
		if ( CustomerLinker::is_staff( (int) $user->ID ) ) {
			return;
		}

		set_transient(
			self::GUEST_LINK_TRANSIENT . $user->ID,
			array(
				'link'  => $link->to_array(),
				'asked' => false,
			),
			SsoLanding::PENDING_TTL
		);
	}

	/**
	 * `template_redirect` callback: ask the signed-in shopper about a waiting guest membership, or handle their answer
	 * (then redirect to the same URL without the parameter).
	 *
	 * @return void
	 */
	public function on_template_redirect(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- confirm_guest_link() verifies this nonce.
		if ( ! isset( $_GET[ self::CONFIRM_GUEST_LINK_PARAM ] ) ) {
			$this->ask_about_guest_link();

			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- See above.
		$nonce       = is_string( $_GET[ self::CONFIRM_GUEST_LINK_PARAM ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::CONFIRM_GUEST_LINK_PARAM ] ) ) : '';
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? sanitize_url( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';

		nocache_headers();
		wp_safe_redirect( $this->confirm_guest_link( $nonce, $request_uri ), 302, 'Pixalink Loyalty' );
		exit;
	}

	/**
	 * The shopper confirmed: link the guest membership waiting for their account.
	 *
	 * @param string $nonce       Nonce from the confirmation link.
	 * @param string $request_uri Request URI (path and query).
	 * @return string Absolute URL to redirect to.
	 */
	public function confirm_guest_link( string $nonce, string $request_uri ): string {
		$target  = SsoLanding::target( remove_query_arg( self::CONFIRM_GUEST_LINK_PARAM, '' !== $request_uri ? $request_uri : '/' ) );
		$user_id = get_current_user_id();
		if ( $user_id < 1 || false === wp_verify_nonce( $nonce, self::guest_link_nonce_action( $user_id ) ) ) {
			return $target;
		}

		$link = self::waiting_guest_link( $user_id );
		delete_transient( self::GUEST_LINK_TRANSIENT . $user_id );
		if ( null === $link ) {
			MemberLanding::notice( ( new LinkException( LinkException::TICKET_INVALID ) )->user_message() );

			return $target;
		}

		if ( UserMeta::is_verified( $user_id ) ) {
			return $target;
		}

		try {
			$this->linker->store( ShopperContext::resolve( $user_id, '', $this->guests ), $link );
			MemberLanding::notice( __( 'Your account is now linked to your loyalty membership.', 'pixalink-loyalty-for-woocommerce' ) );
		} catch ( LinkException $exception ) {
			MemberLanding::notice( $exception->user_message() );
		}

		return $target;
	}

	/**
	 * Show the question once per waiting membership, naming it by its masked number.
	 *
	 * @return void
	 */
	private function ask_about_guest_link(): void {
		$user_id = get_current_user_id();
		$pending = $user_id > 0 ? get_transient( self::GUEST_LINK_TRANSIENT . $user_id ) : false;
		if ( ! is_array( $pending ) || ! empty( $pending['asked'] ) || ! function_exists( 'WC' ) || null === WC()->session ) {
			return;
		}

		$link = self::waiting_guest_link( $user_id );
		if ( null === $link || UserMeta::is_verified( $user_id ) ) {
			delete_transient( self::GUEST_LINK_TRANSIENT . $user_id );

			return;
		}

		$pending['asked'] = true;
		set_transient( self::GUEST_LINK_TRANSIENT . $user_id, $pending, SsoLanding::PENDING_TTL );

		$request_uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? sanitize_url( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		$url         = add_query_arg( self::CONFIRM_GUEST_LINK_PARAM, wp_create_nonce( self::guest_link_nonce_action( $user_id ) ), SsoLanding::target( $request_uri ) );
		MemberLanding::notice( MemberLanding::link_question( Logger::mask_phone( $link->phone_e164 ), $url ) );
	}

	/**
	 * The guest membership waiting for this account, if any.
	 *
	 * @param int $user_id User id.
	 * @return Link|null
	 */
	private static function waiting_guest_link( int $user_id ): ?Link {
		$pending = get_transient( self::GUEST_LINK_TRANSIENT . $user_id );

		return is_array( $pending ) && is_array( $pending['link'] ?? null ) ? Link::from_array( $pending['link'] ) : null;
	}

	/**
	 * Nonce action of the confirmation link (bound to the account; WordPress also binds it to the session).
	 *
	 * @param int $user_id User id.
	 * @return string
	 */
	private static function guest_link_nonce_action( int $user_id ): string {
		return 'pixalink_guest_link_' . $user_id;
	}
}
