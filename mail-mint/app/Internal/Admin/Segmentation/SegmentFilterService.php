<?php
/**
 * Mail Mint Segment Filter Service
 *
 * @author [MRM Team]
 * @email [support@rextheme.com]
 * @package Mint\MRM\Internal\Admin\Segmentation
 * @since 1.25.0
 */

namespace Mint\MRM\Internal\Admin\Segmentation;

use MRM\Common\MrmCommon;
use Mint\MRM\DataBase\Models\ContactGroupModel;
use Mint\MRM\DataBase\Models\CustomFieldModel;
use Mint\MRM\DataBase\Tables\ContactGroupPivotSchema;
use Mint\MRM\DataBase\Tables\ContactMetaSchema;
use Mint\MRM\DataBase\Tables\ContactSchema;
use Mint\MRM\DataBase\Tables\AbandonedCartSchema;
use Mint\MRM\DataBase\Tables\AbandonedCartLinesSchema;
use Mint\MRM\Internal\AbandonedCart\Scheduler\CartLinesFill;
use Mint\MRM\DataBase\Tables\WCOrderIndexSchema;
use Mint\MRM\Internal\Commerce\CountedStatuses;
use Mint\MRM\Internal\Commerce\OrderIndexBuilder;
use Mint\MRM\Internal\Commerce\RfmScorer;
use Mint\MRM\Internal\Commerce\PredictionScorer;
use Mint\MRM\DataBase\Tables\PredictionsSchema;
use Mint\MRM\DataBase\Tables\FormSubmissionsSchema;
use Mint\MRM\DataBase\Tables\RfmScoresSchema;
use Mint\MRM\DataBase\Tables\EngagementTiersSchema;
use Mint\MRM\Utilities\Helper\WPMLHelper;

/**
 * Segment Filter Service
 *
 * Evaluates segment filter rules and generates SQL WHERE clauses.
 * Supports 40+ filter operators for Contact Segment, Primary, Custom, and WooCommerce fields.
 *
 * @package Mint\MRM\Internal\Admin\Segmentation
 * @since 1.25.0
 */
class SegmentFilterService {

	use TutorLmsConditions;
	use LifterLmsConditions;
	use MemberPressConditions;
	use LearnDashConditions;
	use AffiliateWpConditions;
	use EventConditions;

	/**
	 * WHERE clause that matches no contact.
	 *
	 * @var string
	 * @since 1.33.0
	 */
	const MATCH_NOBODY = '1=0';

	/**
	 * The operators each kind of field offers, in the order the builder lists them.
	 *
	 * This is the one list: the builder draws its operator dropdowns from it, and a test
	 * checks that every name here is a condition the engine runs.
	 *
	 * @var array Kind of field => condition names.
	 * @since 1.33.0
	 */
	private static $kind_operators = array(
		'text'          => array( 'contains', 'does_not_contain', 'starts_with', 'ends_with', 'does_not_start_with', 'does_not_end_with', 'are_exactly_in', 'are_not_in', 'is_empty', 'is_not_empty' ),
		'number'        => array( 'greater_than', 'less_than', 'equal', 'does_not_equal', 'at_least', 'at_most', 'between_numbers' ),
		'date'          => array( 'before', 'after', 'in_the_date', 'in_the_between_dates', 'in_the_last_days', 'not_in_the_last_days', 'more_than_days_ago', 'is_empty' ),
		'status'        => array( 'email_subscription_status_is_equal', 'email_subscription_status_is_not_equal' ),
		'pick'          => array( 'pick_any_of', 'pick_all_of', 'pick_none_of' ),
		'checkbox'      => array( 'custom_field_includes_in', 'custom_field_does_not_include_in' ),
		'boolean'       => array( 'is_exist', 'is_not_exist' ),
		'commerce_pick' => array( 'pick_any_of', 'pick_all_of', 'pick_none_of' ),
		'segment'       => array( 'pick_any_of', 'pick_none_of' ),
	);

	/**
	 * The operators offered before the standard set, for a site whose Pro still runs its own
	 * segment engine and would not understand the newer names.
	 *
	 * @var array Kind of field => condition names.
	 * @since 1.33.0
	 */
	private static $older_kind_operators = array(
		'text'          => array( 'contains', 'does_not_contain', 'starts_with', 'ends_with', 'does_not_start_with', 'does_not_end_with', 'are_exactly_in', 'are_not_in' ),
		'number'        => array( 'greater_than', 'less_than', 'equal', 'does_not_equal' ),
		'date'          => array( 'before', 'after', 'in_the_date', 'in_the_between_dates' ),
		'status'        => array( 'email_subscription_status_is_equal', 'email_subscription_status_is_not_equal' ),
		'pick'          => array( 'groups_includes_in', 'groups_does_not_include_in' ),
		'checkbox'      => array( 'custom_field_includes_in', 'custom_field_does_not_include_in' ),
		'boolean'       => array( 'is_exist', 'is_not_exist' ),
		'commerce_pick' => array( 'wc_select_field_includes_in', 'wc_select_field_does_not_include_in' ),
		'segment'       => array( 'pick_any_of', 'pick_none_of' ),
	);

	/**
	 * The kind of each field type the builder knows. A type that is not listed has its own row layout.
	 *
	 * @var array Builder field type => kind of field.
	 * @since 1.33.0
	 */
	private static $type_kinds = array(
		''              => 'text',
		'email'         => 'text',
		'name'          => 'text',
		'address'       => 'text',
		'text'          => 'text',
		'textArea'      => 'text',
		'number'        => 'number',
		'date'          => 'date',
		'status'        => 'status',
		'list'          => 'pick',
		'tag'           => 'pick',
		'selectField'   => 'pick',
		'radioField'    => 'pick',
		'checkboxField' => 'checkbox',
		'boolean'       => 'boolean',
		'wc_select'     => 'commerce_pick',
		'edd_select'    => 'commerce_pick',
		'segment'       => 'segment',
	);

	/**
	 * Conditions that are not offered through the operator table: rows with their own layout
	 * (email engagement, purchased products with a time range) and older names kept for stored segments.
	 *
	 * @var string[]
	 * @since 1.33.0
	 */
	const SPECIAL_CONDITIONS = array( 'top_percent', 'have_been_entered', 'have_not_been_entered', 'groups_includes_in', 'groups_does_not_include_in', 'wc_select_field_includes_in', 'wc_select_field_does_not_include_in', 'wc_purchased_product', 'wc_purchased_category', 'wc_purchased_tag', 'wc_used_coupon', 'wc_product_purchase_count', 'wc_single_order_value', 'wc_coupon_order_count', 'wc_payment_method', 'wc_order_status', 'wc_refunded_order', 'wc_shipping_method', 'wc_purchased_attribute', 'wc_billing_place', 'wc_shipping_place', 'wc_has_abandoned_cart', 'wc_cart_status', 'wc_cart_value', 'wc_cart_count', 'wc_cart_product', 'wc_cart_category', 'wc_viewed_product', 'wc_viewed_category', 'wc_viewed_product_count', 'visited_page', 'wc_added_not_bought', 'wc_lms_enrolled', 'wc_lms_completed', 'wc_lms_not_completed', 'wc_lms_lesson', 'wc_lms_progress', 'wc_lms_inactive', 'wc_tutor_enrolled', 'wc_tutor_completed', 'wc_tutor_not_completed', 'wc_tutor_progress', 'wc_tutor_inactive', 'wc_llms_membership', 'wc_llms_enrolled', 'wc_llms_completed', 'wc_llms_not_completed', 'wc_llms_progress', 'wc_llms_inactive', 'wc_mp_member', 'wc_mp_sub_status', 'wc_ld_group', 'wc_ld_enrolled', 'wc_ld_completed', 'wc_ld_not_completed', 'wc_ld_progress', 'wc_ld_inactive', 'wc_awp_affiliate', 'wc_awp_referrals', 'wc_awp_earnings', 'wc_event_performed', 'wc_event_property', 'wc_automation_entered', 'wc_automation_in', 'wc_automation_completed', 'wc_review_count', 'wc_review_rating', 'wc_reviewed_product', 'wc_bought_not_reviewed', 'wc_sub_status', 'wc_sub_product', 'wc_sub_renewals', 'wc_member_status', 'wc_member_plan', 'wc_rfm_group', 'wc_rfm_score', 'engagement_tier_is', 'wc_form_submitted', 'wc_churn_risk', 'wc_days_overdue', 'wc_is_overdue', 'wc_est_value', 'in_the_next_days', 'wc_funnel_purchased', 'wc_funnel_offer', 'wc_funnel_rejected', 'wc_funnel_revenue', 'wc_funnel_entered', 'wc_funnel_not_bought', 'wc_funnel_step', 'opened_campaign', 'not_opened_campaign', 'email_was_sent', 'email_not_sent', 'email_bounced', 'clicked_any_link', 'not_clicked_any_link', 'opened_email', 'clicked_link', 'total_opens_count', 'total_clicks_count', 'emails_received_count', 'engagement_score' );

	/**
	 * The purchase conditions of spec 0006 and the field each one serves. Saving one needs a Pro
	 * that knows them (see `purchaseFiltersAvailable()`).
	 *
	 * @var string[] Condition => field.
	 * @since 1.33.0
	 */
	const PURCHASE_FILTERS = array(
		'wc_purchased_category'     => 'purchased_categories',
		'wc_purchased_tag'          => 'purchased_tags',
		'wc_used_coupon'            => 'used_coupons',
		'wc_product_purchase_count' => 'product_purchase_count',
		'wc_single_order_value'     => 'single_order_value',
		'wc_coupon_order_count'     => 'coupon_order_count',
		'wc_payment_method'         => 'payment_method',
		'wc_order_status'           => 'order_status',
		'wc_refunded_order'         => 'refunded_order',
		'wc_shipping_method'        => 'shipping_method',
		'wc_purchased_attribute'    => 'purchased_attributes',
		'wc_billing_place'          => 'billing_place',
		'wc_shipping_place'         => 'shipping_place',
	);

	/**
	 * The abandoned cart conditions of spec 0007 and the field each one serves. They run and save
	 * only with a Pro that knows them (see `cartFiltersAvailable()`).
	 *
	 * @var string[] Condition => field.
	 * @since 1.33.0
	 */
	const CART_FILTERS = array(
		'wc_has_abandoned_cart' => 'has_abandoned_cart',
		'wc_cart_status'        => 'cart_status',
		'wc_cart_value'         => 'cart_value',
		'wc_cart_count'         => 'cart_count',
		'wc_cart_product'       => 'cart_products',
		'wc_cart_category'      => 'cart_categories',
	);

	/**
	 * The browsing conditions of spec 0008 and the field each one serves. They run and save only
	 * with a Pro that records browsing (see `browseFiltersAvailable()`).
	 *
	 * @var string[] Condition => field.
	 * @since 1.33.0
	 */
	const BROWSE_FILTERS = array(
		'wc_viewed_product'       => 'viewed_products',
		'wc_viewed_category'      => 'viewed_categories',
		'wc_viewed_product_count' => 'viewed_product_count',
		'visited_page'            => 'visited_page',
		'wc_added_not_bought'     => 'added_not_bought',
	);

	/**
	 * The WPFunnels conditions of spec 0009 and the field each one serves. They run and save only
	 * with a Pro that records funnel events (see `funnelFiltersAvailable()`).
	 *
	 * @var string[] Condition => field.
	 * @since 1.33.0
	 */
	const FUNNEL_FILTERS = array(
		'wc_funnel_purchased' => 'funnel_purchased',
		'wc_funnel_offer'     => 'funnel_bump',
		'wc_funnel_rejected'  => 'funnel_upsell_rejected',
		'wc_funnel_revenue'   => 'funnel_revenue',
		'wc_funnel_entered'   => 'funnel_entered',
		'wc_funnel_not_bought' => 'funnel_not_bought',
		'wc_funnel_step'      => 'funnel_step',
	);

	/**
	 * The fields of the accepted offer condition and the offer each one asks about.
	 *
	 * @var string[] Field => kind.
	 * @since 1.33.0
	 */
	const FUNNEL_OFFER_FIELDS = array(
		'funnel_bump'     => 'bump',
		'funnel_upsell'   => 'upsell',
		'funnel_downsell' => 'downsell',
	);

	/**
	 * The fields of the refused offer condition and the offer each one asks about.
	 *
	 * @var string[] Field => kind.
	 * @since 1.33.0
	 */
	const FUNNEL_REJECT_FIELDS = array(
		'funnel_upsell_rejected'   => 'upsell',
		'funnel_downsell_rejected' => 'downsell',
	);

	/**
	 * The automation activity conditions of spec 0011 and the field each one serves. They read the runs
	 * Free records, and run and save only with a Pro that offers them (see `automationFiltersAvailable()`).
	 *
	 * @var string[] Condition => field.
	 * @since 1.33.0
	 */
	const AUTOMATION_FILTERS = array(
		'wc_automation_entered'   => 'automation_entered',
		'wc_automation_in'        => 'automation_in',
		'wc_automation_completed' => 'automation_completed',
	);

	/**
	 * The product review conditions of spec 0012 and the field each one serves. They read WooCommerce's
	 * reviews live, and run and save only with a Pro that offers them (see `reviewFiltersAvailable()`).
	 *
	 * @var string[] Condition => field.
	 * @since 1.33.0
	 */
	const REVIEW_FILTERS = array(
		'wc_review_count'        => 'review_count',
		'wc_review_rating'       => 'review_rating',
		'wc_reviewed_product'    => 'reviewed_products',
		'wc_bought_not_reviewed' => 'bought_not_reviewed',
	);

	/**
	 * The Creator LMS conditions of spec 0010 and the field each one serves. They read Creator LMS's own
	 * tables live, and run and save only with a Pro that offers them (see `lmsFiltersAvailable()`).
	 *
	 * @var string[] Condition => field.
	 * @since 1.33.0
	 */
	const LMS_FILTERS = array(
		'wc_lms_enrolled'      => 'lms_enrolled',
		'wc_lms_completed'     => 'lms_completed',
		'wc_lms_not_completed' => 'lms_not_completed',
		'wc_lms_lesson'        => 'lms_lesson',
		'wc_lms_progress'      => 'lms_progress',
		'wc_lms_inactive'      => 'lms_inactive',
	);

	/**
	 * The WooCommerce Subscriptions conditions of spec 0013 and the field each one serves. They read the
	 * subscriptions live, and run and save only with a Pro that offers them (see `subscriptionFiltersAvailable()`).
	 *
	 * @var string[] Condition => field.
	 * @since 1.33.0
	 */
	const SUBSCRIPTION_FILTERS = array(
		'wc_sub_status'   => 'sub_status',
		'wc_sub_product'  => 'sub_product',
		'wc_sub_renewals' => 'sub_renewals',
	);

	/**
	 * The subscription date fields of spec 0013: the stored date each one reads, and the operators it takes.
	 * They are date rows, so the operator is the condition and the field picks the query.
	 *
	 * @var array Field => array( meta key, operators ).
	 * @since 1.33.0
	 */
	const SUBSCRIPTION_DATES = array(
		'sub_start_date'   => array( '_schedule_start', array( 'before', 'after', 'in_the_date', 'in_the_between_dates', 'in_the_last_days', 'more_than_days_ago' ) ),
		'sub_next_payment' => array( '_schedule_next_payment', array( 'before', 'after', 'in_the_date', 'in_the_between_dates', 'in_the_last_days', 'more_than_days_ago', 'in_the_next_days' ) ),
		'sub_trial_end'    => array( '_schedule_trial_end', array( 'before', 'after', 'in_the_date', 'in_the_between_dates', 'in_the_last_days', 'more_than_days_ago', 'in_the_next_days' ) ),
		'sub_end_date'     => array( '_schedule_end', array( 'before', 'after', 'in_the_date', 'in_the_between_dates', 'in_the_last_days', 'more_than_days_ago', 'in_the_next_days' ) ),
	);

	/**
	 * The subscription statuses of WooCommerce Subscriptions, used when the plugin is off (spec 0013, AC-1).
	 *
	 * @var string[]
	 * @since 1.33.0
	 */
	const SUBSCRIPTION_STATUSES = array( 'wc-pending', 'wc-active', 'wc-on-hold', 'wc-cancelled', 'wc-switched', 'wc-expired', 'wc-pending-cancel' );

	/**
	 * The WooCommerce Memberships conditions of spec 0014 and the field each one serves. They read the
	 * memberships live, and run and save only with a Pro that offers them (see `membershipFiltersAvailable()`).
	 *
	 * @var string[] Condition => field.
	 * @since 1.33.0
	 */
	const MEMBERSHIP_FILTERS = array(
		'wc_member_status' => 'member_status',
		'wc_member_plan'   => 'member_plan',
	);

	/**
	 * The RFM conditions of spec 0016 and the field each one belongs to. They read the nightly scores,
	 * and run and save only with a Pro that offers them (see `rfmFiltersAvailable()`).
	 *
	 * @var string[] Condition => field.
	 * @since 1.33.0
	 */
	const RFM_FILTERS = array(
		'wc_rfm_group' => 'rfm_group',
	);

	/**
	 * The RFM score fields, served by `wc_rfm_score`, and the column each one reads.
	 *
	 * @var string[] Field => column.
	 * @since 1.33.0
	 */
	const RFM_SCORES = array(
		'rfm_recency'   => 'r_score',
		'rfm_frequency' => 'f_score',
		'rfm_monetary'  => 'm_score',
	);

	/**
	 * The RFM group keys, as `RfmScorer` writes them.
	 *
	 * @var string[]
	 * @since 1.33.0
	 */
	const RFM_GROUPS = array( 'champions', 'loyal', 'potential_loyalists', 'new', 'need_attention', 'at_risk', 'cannot_lose', 'lost' );

	/**
	 * The engagement tier keys of spec 0017, as `EngagementScorer` writes them.
	 *
	 * @var string[]
	 * @since 1.33.0
	 */
	const ENGAGEMENT_TIERS = array( 'highly_engaged', 'engaged', 'unengaged', 'dormant' );

	/**
	 * The churn risk keys of spec 0018, as `PredictionScorer` writes them. They are estimates.
	 *
	 * @var string[]
	 * @since 1.33.0
	 */
	const CHURN_RISKS = array( 'low', 'medium', 'high' );

	/**
	 * The Mail Mint form conditions of spec 0019 and the field each one belongs to. They read the form
	 * submissions, and run and save only with a Pro that offers them (see `formFiltersAvailable()`).
	 *
	 * @var string[] Condition => field.
	 * @since 1.33.0
	 */
	const FORM_FILTERS = array(
		'wc_form_submitted' => 'form_submitted',
	);

	/**
	 * The Tutor LMS course conditions of spec 0019 (child 0004) and the field each one belongs to. They read
	 * Tutor's own data live, and run and save only with a Pro that offers them (see `tutorFiltersAvailable()`).
	 *
	 * @var string[] Condition => field.
	 * @since 1.33.0
	 */
	const TUTOR_FILTERS = array(
		'wc_tutor_enrolled'      => 'tutor_enrolled',
		'wc_tutor_completed'     => 'tutor_completed',
		'wc_tutor_not_completed' => 'tutor_not_completed',
		'wc_tutor_progress'      => 'tutor_progress',
		'wc_tutor_inactive'      => 'tutor_inactive',
	);

	/**
	 * The Tutor LMS enrollment date field and the operators it takes. Like the membership dates, the row's
	 * condition is the operator.
	 *
	 * @var array Field => operators.
	 * @since 1.33.0
	 */
	const TUTOR_DATES = array(
		'tutor_enrolled_date' => array( 'before', 'after', 'in_the_date', 'in_the_between_dates', 'in_the_last_days', 'in_the_next_days' ),
	);

	/**
	 * The LifterLMS conditions of spec 0019 (child 0005) and the field each one belongs to. They read
	 * LifterLMS's own `lifterlms_user_postmeta` table live, and run and save only with a Pro that offers
	 * them (see `lifterFiltersAvailable()`).
	 *
	 * @var string[] Condition => field.
	 * @since 1.33.0
	 */
	const LIFTER_FILTERS = array(
		'wc_llms_membership'    => 'llms_membership',
		'wc_llms_enrolled'      => 'llms_enrolled',
		'wc_llms_completed'     => 'llms_completed',
		'wc_llms_not_completed' => 'llms_not_completed',
		'wc_llms_progress'      => 'llms_progress',
		'wc_llms_inactive'      => 'llms_inactive',
	);

	/**
	 * The LifterLMS enrollment date field and the operators it takes.
	 *
	 * @var array Field => operators.
	 * @since 1.33.0
	 */
	const LIFTER_DATES = array(
		'llms_enrolled_date' => array( 'before', 'after', 'in_the_date', 'in_the_between_dates', 'in_the_last_days', 'in_the_next_days' ),
	);

	/**
	 * The MemberPress conditions of spec 0019 (child 0002) and the field each one belongs to. They read
	 * MemberPress's own transaction and subscription tables live, and run and save only with a Pro that
	 * offers them (see `memberpressFiltersAvailable()`).
	 *
	 * @var string[] Condition => field.
	 * @since 1.33.0
	 */
	const MEMBERPRESS_FILTERS = array(
		'wc_mp_member'     => 'mp_member',
		'wc_mp_sub_status' => 'mp_sub_status',
	);

	/**
	 * The MemberPress expiry date field and the operators it takes.
	 *
	 * @var array Field => operators.
	 * @since 1.33.0
	 */
	const MEMBERPRESS_DATES = array(
		'mp_expiry' => array( 'before', 'after', 'in_the_date', 'in_the_between_dates', 'in_the_last_days', 'more_than_days_ago', 'in_the_next_days' ),
	);

	/**
	 * The subscription statuses MemberPress stores (`MeprSubscription`).
	 *
	 * @var string[]
	 * @since 1.33.0
	 */
	const MEMBERPRESS_SUB_STATUSES = array( 'pending', 'active', 'suspended', 'cancelled' );

	/**
	 * The LearnDash conditions of spec 0019 (child 0003) and the field each one belongs to. They read
	 * LearnDash's own usermeta, post meta and activity table live, and run and save only with a Pro that
	 * offers them (see `learndashFiltersAvailable()`).
	 *
	 * @var string[] Condition => field.
	 * @since 1.33.0
	 */
	const LEARNDASH_FILTERS = array(
		'wc_ld_group'         => 'ld_group',
		'wc_ld_enrolled'      => 'ld_enrolled',
		'wc_ld_completed'     => 'ld_completed',
		'wc_ld_not_completed' => 'ld_not_completed',
		'wc_ld_progress'      => 'ld_progress',
		'wc_ld_inactive'      => 'ld_inactive',
	);

	/**
	 * The LearnDash enrollment date field and the operators it takes.
	 *
	 * @var array Field => operators.
	 * @since 1.33.0
	 */
	const LEARNDASH_DATES = array(
		'ld_enrolled_date' => array( 'before', 'after', 'in_the_date', 'in_the_between_dates', 'in_the_last_days', 'in_the_next_days' ),
	);

	/**
	 * The AffiliateWP conditions of spec 0019 (child 0006) and the field each one belongs to. They read
	 * AffiliateWP's own affiliate and referral tables live, and run and save only with a Pro that offers
	 * them (see `affiliatewpFiltersAvailable()`).
	 *
	 * @var string[] Condition => field.
	 * @since 1.33.0
	 */
	const AFFILIATEWP_FILTERS = array(
		'wc_awp_affiliate' => 'awp_affiliate',
		'wc_awp_referrals' => 'awp_referrals',
		'wc_awp_earnings'  => 'awp_earnings',
	);

	/**
	 * The custom event conditions of spec 0020 and the field each one belongs to. They read Mail Mint's own
	 * event tables, and run and save only with a Pro that offers them (see `eventFiltersAvailable()`).
	 *
	 * @var string[] Condition => field.
	 * @since 1.33.0
	 */
	const EVENT_FILTERS = array(
		'wc_event_performed' => 'event_performed',
		'wc_event_property'  => 'event_property',
	);

	/**
	 * The operators of the Event Property row, by the property's type.
	 *
	 * @var array Type => operators.
	 * @since 1.33.0
	 */
	const EVENT_PROPERTY_OPERATORS = array(
		'text'   => array( 'equals', 'not_equals', 'contains' ),
		'number' => array( 'greater_than', 'less_than', 'equal', 'does_not_equal', 'at_least', 'at_most', 'between_numbers' ),
		'bool'   => array( 'is_yes', 'is_no' ),
	);

	/**
	 * The affiliate statuses AffiliateWP stores.
	 *
	 * @var string[]
	 * @since 1.33.0
	 */
	const AFFILIATEWP_STATUSES = array( 'active', 'inactive', 'pending', 'rejected' );

	/**
	 * The prediction conditions of spec 0018 and the field each one belongs to. They read the nightly
	 * predictions, and run and save only with a Pro that offers them (see `predictionFiltersAvailable()`).
	 *
	 * @var string[] Condition => field.
	 * @since 1.33.0
	 */
	const PREDICTION_FILTERS = array(
		'wc_churn_risk'   => 'churn_risk',
		'wc_days_overdue' => 'days_overdue',
		'wc_is_overdue'   => 'is_overdue',
		'wc_est_value'    => 'est_value',
	);

	/**
	 * The expected next order date field of spec 0018 and the operators it takes. Like the subscription
	 * dates, the row's condition is the operator, but the dates are site local days, not GMT moments.
	 *
	 * @var array Field => operators.
	 * @since 1.33.0
	 */
	const PREDICTION_DATES = array(
		'predicted_next_order' => array( 'before', 'after', 'in_the_date', 'in_the_between_dates', 'in_the_last_days', 'more_than_days_ago', 'in_the_next_days' ),
	);

	/**
	 * The membership date fields of spec 0014: the stored date each one reads, and the operators it takes.
	 *
	 * @var array[] Field => array( meta key, operators ).
	 * @since 1.33.0
	 */
	const MEMBERSHIP_DATES = array(
		'member_start_date'  => array( '_start_date', array( 'before', 'after', 'in_the_date', 'in_the_between_dates', 'in_the_last_days', 'more_than_days_ago' ) ),
		'member_expiry_date' => array( '_end_date', array( 'before', 'after', 'in_the_date', 'in_the_between_dates', 'in_the_last_days', 'more_than_days_ago', 'in_the_next_days' ) ),
	);

	/**
	 * The membership statuses used when WooCommerce Memberships is off (spec 0014, AC-1).
	 *
	 * @var string[]
	 * @since 1.33.0
	 */
	const MEMBERSHIP_STATUSES = array( 'wcm-active', 'wcm-delayed', 'wcm-complimentary', 'wcm-pending', 'wcm-paused', 'wcm-expired', 'wcm-cancelled', 'wcm-free_trial' );

	/**
	 * The statuses a tracked cart can have.
	 *
	 * @var string[]
	 * @since 1.33.0
	 */
	const CART_STATUSES = array( 'pending', 'abandoned', 'recovered', 'lost' );

	/**
	 * The most category terms one row may reach once each pick brings its subcategories.
	 *
	 * @var int
	 * @since 1.33.0
	 */
	const MAX_CATEGORY_TERMS = 500;

	/**
	 * The purchase conditions that compare a number, and whether that number is a count or an amount.
	 *
	 * @var string[] Condition => `count` or `amount`.
	 * @since 1.33.0
	 */
	const NUMBER_ROWS = array(
		'wc_product_purchase_count' => 'count',
		'wc_single_order_value'     => 'amount',
		'wc_coupon_order_count'     => 'count',
		'wc_viewed_product_count'   => 'count',
		'wc_funnel_revenue'         => 'amount',
		'wc_review_count'           => 'count',
		'wc_sub_renewals'           => 'count',
		'wc_awp_referrals'          => 'count',
		'wc_awp_earnings'           => 'amount',
		'wc_event_performed'        => 'count',
	);

	/**
	 * The number operators a purchase row may use (spec 0004's number set).
	 *
	 * @var string[]
	 * @since 1.33.0
	 */
	const NUMBER_OPERATORS = array( 'greater_than', 'less_than', 'equal', 'does_not_equal', 'at_least', 'at_most', 'between_numbers' );

	/**
	 * Fields that offer "In the top (%)", and the customer totals column each one ranks.
	 *
	 * @var string[] Field => column.
	 * @since 1.33.0
	 */
	const TOP_PERCENT_COLUMNS = array(
		'total_order_value'   => 'total_order_value',
		'average_order_value' => 'aov',
	);

	/**
	 * The most groups a segment may have, and the most rows a group may have.
	 *
	 * @since 1.33.0
	 */
	const MAX_GROUPS     = 20;
	const MAX_GROUP_ROWS = 20;

	/**
	 * How deep segments may use other segments: A may use B, B may use C, C may use none.
	 *
	 * @since 1.33.0
	 */
	const MAX_SEGMENT_DEPTH = 2;

	/**
	 * The most segments one Segment row may pick.
	 *
	 * @since 1.33.0
	 */
	const MAX_SEGMENT_PICKS = 10;

	/**
	 * Ids of the saved segments being built right now, outermost first. Used to stop loops.
	 *
	 * @var int[]
	 * @since 1.33.0
	 */
	private $segment_chain = array();

	/**
	 * How many Segment rows deep the definition being built sits.
	 *
	 * @var int
	 * @since 1.33.0
	 */
	private $segment_depth = 0;

	/**
	 * Set when a Segment row inside the definition being built cannot run.
	 *
	 * @var bool
	 * @since 1.33.0
	 */
	private $segment_row_failed = false;

	/**
	 * The plugins a row could not read in this definition, for the preview to name (spec 0019, AC-5).
	 *
	 * @var string[]
	 * @since 1.33.0
	 */
	private $unreadable_plugins = array();

	/**
	 * The columns of each table another plugin owns, asked once per process (spec 0019). A table that
	 * is missing is an empty list.
	 *
	 * @var array[] Full table name => column names.
	 * @since 1.33.0
	 */
	private static $plugin_tables = array();

	/**
	 * Which Creator LMS tables exist, asked once per request.
	 *
	 * @var bool[]
	 * @since 1.33.0
	 */
	private static $lms_tables = array();

	/**
	 * Field names the built in conditions understand, whatever plugin is active right now.
	 *
	 * Custom field slugs and the fields of registered conditions are added by knownFields().
	 *
	 * @var array
	 * @since 1.33.0
	 */
	private static $builtin_fields = array(
		// Contact.
		'status',
		'list',
		'tag',
		'email',
		'first_name',
		'last_name',
		'phone_number',
		'date_of_birth',
		'gender',
		'address_line_1',
		'address_line_2',
		'city',
		'postal',
		'country',
		'state',
		'company',
		'designation',
		'timezone',
		'last_update',
		// Email engagement.
		'opened_email',
		'clicked_link',
		'email_was_sent',
		'total_opens_count',
		'total_clicks_count',
		'emails_received_count',
		'email_bounced',
		// WooCommerce.
		'first_order_date',
		'last_order_date',
		'purchased_products',
		'purchased_tags',
		'purchased_categories',
		'has_made_a_purchase',
		'total_order_count',
		'total_order_value',
		'average_order_value',
		'used_coupons',
		'product_purchase_count',
		'single_order_value',
		'coupon_order_count',
		'payment_method',
		'order_status',
		'refunded_order',
		'shipping_method',
		'purchased_attributes',
		'billing_place',
		'shipping_place',
		// Abandoned carts.
		'has_abandoned_cart',
		'cart_status',
		'cart_value',
		'cart_count',
		'cart_products',
		'cart_categories',
		'viewed_products',
		'viewed_categories',
		'viewed_product_count',
		'visited_page',
		'last_site_visit',
		'added_not_bought',
		'funnel_purchased',
		'funnel_bump',
		'funnel_upsell',
		'funnel_downsell',
		'funnel_revenue',
		'funnel_upsell_rejected',
		'funnel_downsell_rejected',
		'funnel_entered',
		'funnel_not_bought',
		'funnel_step',
		// Creator LMS.
		'lms_enrolled',
		'lms_completed',
		'lms_not_completed',
		'lms_lesson',
		'lms_progress',
		'lms_inactive',
		'lms_last_activity',
		// Tutor LMS.
		'tutor_enrolled',
		'tutor_completed',
		'tutor_not_completed',
		'tutor_progress',
		'tutor_inactive',
		'tutor_enrolled_date',
		// LifterLMS.
		'llms_membership',
		'llms_enrolled',
		'llms_completed',
		'llms_not_completed',
		'llms_progress',
		'llms_inactive',
		'llms_enrolled_date',
		// MemberPress.
		'mp_member',
		'mp_sub_status',
		'mp_expiry',
		// LearnDash.
		'ld_group',
		'ld_enrolled',
		'ld_completed',
		'ld_not_completed',
		'ld_progress',
		'ld_inactive',
		'ld_enrolled_date',
		// AffiliateWP.
		'awp_affiliate',
		'awp_referrals',
		'awp_earnings',
		// Custom events.
		'event_performed',
		'event_property',
		// Automation activity.
		'automation_entered',
		'automation_in',
		'automation_completed',
		'review_count',
		'review_rating',
		'reviewed_products',
		'bought_not_reviewed',
		'sub_status',
		'sub_product',
		'sub_renewals',
		'sub_start_date',
		'sub_next_payment',
		'sub_trial_end',
		'sub_end_date',
		'member_status',
		'member_plan',
		'member_start_date',
		'member_expiry_date',
		'rfm_group',
		'rfm_recency',
		'rfm_frequency',
		'rfm_monetary',
		'engagement_tier',
		'form_submitted',
		'churn_risk',
		'days_overdue',
		'is_overdue',
		'est_value',
		'predicted_next_order',
		// Easy Digital Downloads.
		'edd_first_order_date',
		'edd_last_order_date',
		'edd_purchased_products',
		'edd_purchased_categories',
		'edd_purchased_tags',
		'edd_has_made_a_purchase',
		'edd_total_order_count',
		'edd_total_order_value',
		'edd_average_order_value',
	);

	/**
	 * Conditions added through the `mailmint_segment_conditions` filter, read once per instance.
	 *
	 * @var array|null
	 * @since 1.33.0
	 */
	private $registered_conditions = null;

	/**
	 * Slugs of checkbox custom fields, cached per request.
	 *
	 * @var array|null
	 * @since 1.33.0
	 */
	private static $checkbox_field_slugs = null;

	/**
	 * Contact primary fields (direct column access)
	 *
	 * @var array
	 * @since 1.25.0
	 */
	private static $contact_primary_field = array(
		'email',
		'first_name',
		'last_name',
		'status',
		'list',
		'tag',
	);

	/**
	 * Filter conditions that may be dispatched from a segment filter rule.
	 *
	 * @var array
	 * @since 1.31.5
	 */
	private static $filter_conditions = array(
		'are_exactly_in',
		'are_not_in',
		'contains',
		'does_not_contain',
		'starts_with',
		'does_not_start_with',
		'ends_with',
		'does_not_end_with',
		'have_been_entered',
		'have_not_been_entered',
		'email_subscription_status_is_equal',
		'email_subscription_status_is_not_equal',
		'greater_than',
		'less_than',
		'equal',
		'does_not_equal',
		'before',
		'after',
		'in_the_date',
		'in_the_between_dates',
		'groups_includes_in',
		'groups_does_not_include_in',
		'custom_field_includes_in',
		'custom_field_does_not_include_in',
		'is_exist',
		'is_not_exist',
		'wc_select_field_includes_in',
		'wc_select_field_does_not_include_in',
		'pick_any_of',
		'pick_all_of',
		'pick_none_of',
		'is_empty',
		'is_not_empty',
		'in_the_last_days',
		'not_in_the_last_days',
		'more_than_days_ago',
		'at_least',
		'at_most',
		'between_numbers',
		'top_percent',
		'wc_purchased_product',
		'wc_purchased_category',
		'wc_purchased_tag',
		'wc_used_coupon',
		'wc_product_purchase_count',
		'wc_single_order_value',
		'wc_coupon_order_count',
		'wc_payment_method',
		'wc_order_status',
		'wc_refunded_order',
		'wc_shipping_method',
		'wc_purchased_attribute',
		'wc_billing_place',
		'wc_shipping_place',
		'wc_has_abandoned_cart',
		'wc_cart_status',
		'wc_cart_value',
		'wc_cart_count',
		'wc_cart_product',
		'wc_cart_category',
		'wc_viewed_product',
		'wc_viewed_category',
		'wc_viewed_product_count',
		'visited_page',
		'wc_added_not_bought',
		'wc_funnel_purchased',
		'wc_funnel_offer',
		'wc_funnel_revenue',
		'wc_funnel_rejected',
		'wc_funnel_entered',
		'wc_funnel_not_bought',
		'wc_funnel_step',
		'wc_lms_enrolled',
		'wc_lms_completed',
		'wc_lms_not_completed',
		'wc_lms_lesson',
		'wc_lms_progress',
		'wc_lms_inactive',
		'wc_tutor_enrolled',
		'wc_tutor_completed',
		'wc_tutor_not_completed',
		'wc_tutor_progress',
		'wc_tutor_inactive',
		'wc_llms_membership',
		'wc_llms_enrolled',
		'wc_llms_completed',
		'wc_llms_not_completed',
		'wc_llms_progress',
		'wc_llms_inactive',
		'wc_mp_member',
		'wc_mp_sub_status',
		'wc_ld_group',
		'wc_ld_enrolled',
		'wc_ld_completed',
		'wc_ld_not_completed',
		'wc_ld_progress',
		'wc_ld_inactive',
		'wc_awp_affiliate',
		'wc_awp_referrals',
		'wc_awp_earnings',
		'wc_event_performed',
		'wc_event_property',
		'wc_automation_entered',
		'wc_automation_in',
		'wc_automation_completed',
		'wc_review_count',
		'wc_review_rating',
		'wc_reviewed_product',
		'wc_bought_not_reviewed',
		'wc_sub_status',
		'wc_sub_product',
		'wc_sub_renewals',
		'wc_member_status',
		'wc_member_plan',
		'wc_rfm_group',
		'wc_rfm_score',
		'engagement_tier_is',
		'wc_form_submitted',
		'wc_churn_risk',
		'wc_days_overdue',
		'wc_is_overdue',
		'wc_est_value',
		'in_the_next_days',
		'opened_campaign',
		'not_opened_campaign',
		'email_was_sent',
		'email_not_sent',
		'email_bounced',
		'clicked_any_link',
		'not_clicked_any_link',
		'opened_email',
		'clicked_link',
		'total_opens_count',
		'total_clicks_count',
		'emails_received_count',
		'engagement_score',
	);

	/**
	 * WooCommerce select fields that map to a filter method.
	 *
	 * @var array
	 * @since 1.31.5
	 */
	private static $wc_select_fields = array(
		'purchased_products',
		'purchased_tags',
		'purchased_categories',
		'used_coupons',
		'edd_purchased_products',
		'edd_purchased_categories',
		'edd_purchased_tags',
	);

	/**
	 * Build WHERE clause from segment filters using sequential accumulation.
	 *
	 * Traverses every filter in order. Each filter's logical connector joins it
	 * to the already-accumulated expression, not just to the adjacent filter.
	 *
	 * @param array $filters Segment filter array.
	 * @return string SQL WHERE clause.
	 * @since 1.25.0
	 */
	public function buildWhereClause( array $filters ) {
		if ( ! is_array( $filters ) || empty( $filters ) ) {
			return self::MATCH_NOBODY;
		}

		return $this->withSegmentGuard(
			function () use ( $filters ) {
				return $this->buildFromAnyFormat( $filters );
			}
		);
	}

	/**
	 * Build a WHERE clause from rows in any of the stored shapes.
	 *
	 * @param array $filters Segment filter array, not empty.
	 * @return string SQL WHERE clause.
	 * @since 1.33.0
	 */
	private function buildFromAnyFormat( array $filters ) {
		$first = reset( $filters );
		$where = '';

		if ( is_array( $first ) && isset( $first[0] ) && is_array( $first[0] ) && isset( $first[0]['name'] ) ) {
			// Grouped API format: {0: [{name, condition, value}, ...], 1: [...]} — sent by frontend.
			$where = $this->buildFromGroupedFormat( $filters );
		} elseif ( is_array( $first ) && isset( $first['field'] ) ) {
			// UI format: [{field:{value:...}, action_condition:{value:...}, action_values:{...}, condition_logic:'AND'}]
			$where = $this->buildFromUiFormat( $filters );
		} elseif ( is_array( $first ) && isset( $first['name'] ) ) {
			// Flat prepared format: [{name:..., condition:..., value:[...], condition_logic:'AND'}]
			$where = $this->buildFromFlatFormat( $filters );
		}

		// Filters with no usable condition match nobody.
		return '' === $where ? self::MATCH_NOBODY : $where;
	}

	/**
	 * The older order total fields. Without a time range they read the stored totals, as they always
	 * have; with one they are worked out from the orders in range.
	 *
	 * @var string[]
	 * @since 1.33.0
	 */
	const TOTAL_FIELDS = array( 'total_order_count', 'total_order_value', 'average_order_value', 'has_made_a_purchase' );

	/**
	 * Whether a row asks one of the order total fields about a time range.
	 *
	 * @param string $filter_name Field name.
	 * @param array  $row The row's settings.
	 * @return bool
	 * @since 1.33.0
	 */
	private static function has_totals_range( $filter_name, array $row ) {
		return in_array( $filter_name, self::TOTAL_FIELDS, true ) && ! empty( $row['timeframe'] ) && 'all_time' !== $row['timeframe'];
	}

	/**
	 * An order total condition over the counted orders of a time range. As without a range, a
	 * number condition only looks at people who have an order to count.
	 *
	 * @param string $filter_name One of TOTAL_FIELDS.
	 * @param string $condition The row's condition.
	 * @param array  $filter_value The number compared with, or the lower end of a range.
	 * @param array  $full_filter The whole row.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function totals_in_range( $filter_name, $condition, array $filter_value, array $full_filter ) {
		global $wpdb;

		$window = $this->purchase_window( $full_filter );
		if ( null === $window || ! $this->order_index_ready() ) {
			return '';
		}

		if ( 'has_made_a_purchase' === $filter_name ) {
			if ( ! in_array( $condition, array( 'is_exist', 'is_not_exist' ), true ) ) {
				return '';
			}

			return 'c1.email ' . ( 'is_not_exist' === $condition ? 'NOT IN' : 'IN' ) . ' ( ' . $this->order_emails( CountedStatuses::sql( 'o' ) . $window ) . ' )';
		}

		$compare = array(
			'greater_than'    => '>',
			'less_than'       => '<',
			'equal'           => '=',
			'does_not_equal'  => '<>',
			'at_least'        => '>=',
			'at_most'         => '<=',
			'between_numbers' => '>=',
		);
		$numbers = array( isset( $filter_value[0] ) ? $filter_value[0] : '' );
		if ( 'between_numbers' === $condition ) {
			$numbers[] = isset( $full_filter['value_end'] ) ? $full_filter['value_end'] : '';
		}
		if ( ! isset( $compare[ $condition ] ) || count( array_filter( $numbers, 'is_numeric' ) ) !== count( $numbers ) ) {
			return '';
		}

		// The same sums CustomerTotals stores: child orders add money but are not counted as orders.
		$totals = array(
			'total_order_count'   => 'SUM( t.parent_id = 0 )',
			'total_order_value'   => 'SUM( t.net )',
			'average_order_value' => 'IFNULL( ROUND( SUM( t.net ) / NULLIF( SUM( t.parent_id = 0 ), 0 ), ' . absint( get_option( 'woocommerce_price_num_decimals', 2 ) ) . ' ), 0 )',
		);
		$total  = $totals[ $filter_name ];
		$having = $wpdb->prepare( "{$total} {$compare[ $condition ]} %f", $numbers[0] ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( 'between_numbers' === $condition ) {
			$having .= $wpdb->prepare( " AND {$total} <= %f", $numbers[1] ); // phpcs:ignore WordPress.DB.PreparedSQL
		}

		$orders = $wpdb->prefix . WCOrderIndexSchema::$table_name;
		$test   = CountedStatuses::sql( 'o' ) . $window;
		$one    = "o.order_id, o.parent_id, o.total - o.refunded_total AS net FROM `{$orders}` AS o WHERE {$test}";

		// UNION, not UNION ALL: an order whose two emails are the same counts once.
		return "c1.email IN ( SELECT e.email FROM ( SELECT t.email FROM ( SELECT o.billing_email AS email, {$one} UNION SELECT o.account_email AS email, {$one} ) AS t WHERE t.email <> '' GROUP BY t.email HAVING {$having} ) AS e )";
	}

	/**
	 * Whether a value is a whole percentage from 1 to 99.
	 *
	 * @param mixed $value The value as sent.
	 * @return bool
	 * @since 1.33.0
	 */
	private static function is_percent( $value ) {
		return is_scalar( $value ) && ctype_digit( (string) $value ) && $value >= 1 && $value <= 99;
	}

	/**
	 * Customers in the top N percent of all customers with an order, by total spent or average order value.
	 * Customers level with the last one in are included.
	 *
	 * @param string $filter_name Field name.
	 * @param array  $filter_value The percentage.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function top_percent( $filter_name, $filter_value ) {
		global $wpdb;

		$percent = reset( $filter_value );
		$percent = is_array( $percent ) && isset( $percent['value'] ) ? $percent['value'] : $percent;
		if ( ! isset( self::TOP_PERCENT_COLUMNS[ $filter_name ] ) || ! self::is_percent( $percent ) ) {
			return '';
		}

		$column    = self::TOP_PERCENT_COLUMNS[ $filter_name ];
		$table     = $wpdb->prefix . 'mint_wc_customers';
		$customers = "SELECT email_address, MAX( {$column} ) AS amount FROM {$table} WHERE total_order_count >= 1 AND email_address <> '' GROUP BY email_address";
		$count     = (int) $wpdb->get_var( "SELECT COUNT(*) FROM ( {$customers} ) AS t" ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $count ) {
			return '';
		}
		$last = (int) ceil( $count * $percent / 100 ) - 1;

		// The cut off stays inside SQL: a money value passed through PHP loses precision and splits ties.
		return "c1.email IN ( SELECT p.email_address FROM ( {$customers} ) AS p WHERE p.amount >= ( SELECT r.amount FROM ( {$customers} ) AS r ORDER BY r.amount DESC LIMIT {$last}, 1 ) )";
	}

	/**
	 * Build the SQL for one known condition, in brackets so it joins safely with AND and OR.
	 *
	 * A condition that produces no SQL (an empty pick, a field the operator does not support)
	 * matches nobody instead of breaking the query.
	 *
	 * @param string $filter_name Field name.
	 * @param string $filter_condition Condition name, already checked by is_filter_condition().
	 * @param array  $filter_value Sanitized values.
	 * @param array  $full_filter The whole filter row.
	 * @return string
	 * @since 1.33.0
	 */
	private function fragment( $filter_name, $filter_condition, $filter_value, $full_filter ) {
		$registered = $this->registered_conditions();

		// Routed by field even when membership rows cannot run, so it never reads a contact's own field.
		if ( isset( self::MEMBERSHIP_DATES[ $filter_name ] ) ) {
			$sql = $this->membership_date_match( $filter_name, $filter_condition, (array) $filter_value, (array) $full_filter );

			return '' === $sql ? self::MATCH_NOBODY : "( {$sql} )";
		}

		if ( isset( self::LEARNDASH_DATES[ $filter_name ] ) ) {
			$sql = $this->learndash_date_match( $filter_name, $filter_condition, (array) $filter_value, (array) $full_filter );

			return '' === $sql ? self::MATCH_NOBODY : "( {$sql} )";
		}

		if ( isset( self::MEMBERPRESS_DATES[ $filter_name ] ) ) {
			$sql = $this->memberpress_date_match( $filter_name, $filter_condition, (array) $filter_value, (array) $full_filter );

			return '' === $sql ? self::MATCH_NOBODY : "( {$sql} )";
		}

		if ( isset( self::LIFTER_DATES[ $filter_name ] ) ) {
			$sql = $this->lifter_date_match( $filter_name, $filter_condition, (array) $filter_value, (array) $full_filter );

			return '' === $sql ? self::MATCH_NOBODY : "( {$sql} )";
		}

		if ( isset( self::TUTOR_DATES[ $filter_name ] ) ) {
			$sql = $this->tutor_date_match( $filter_name, $filter_condition, (array) $filter_value, (array) $full_filter );

			return '' === $sql ? self::MATCH_NOBODY : "( {$sql} )";
		}

		if ( isset( self::PREDICTION_DATES[ $filter_name ] ) ) {
			$sql = $this->prediction_date_match( $filter_name, $filter_condition, (array) $filter_value, (array) $full_filter );
		} elseif ( isset( self::SUBSCRIPTION_DATES[ $filter_name ] ) ) {
			$sql = $this->subscription_date_match( $filter_name, $filter_condition, (array) $filter_value, (array) $full_filter );
		} elseif ( self::has_totals_range( $filter_name, (array) $full_filter ) ) {
			$sql = $this->totals_in_range( $filter_name, $filter_condition, (array) $filter_value, (array) $full_filter );
		} else {
			// A registered condition owns its own binding: the engine does not escape what it returns.
			$sql = isset( $registered[ $filter_condition ] )
				? call_user_func( $registered[ $filter_condition ]['callback'], $filter_name, $filter_value, $full_filter )
				: $this->$filter_condition( $filter_name, $filter_value, $full_filter );
		}

		$sql = is_string( $sql ) ? trim( $sql ) : '';

		return '' === $sql ? self::MATCH_NOBODY : '(' . $sql . ')';
	}

	/**
	 * Build WHERE from grouped API format.
	 *
	 * @param array $groups Grouped filters {0:[...], 1:[...]}.
	 * @return string SQL WHERE clause.
	 * @since 1.25.0
	 */
	private function buildFromGroupedFormat( array $groups ): string {
		$accumulated = '';

		foreach ( $groups as $group_index => $filter_group ) {
			if ( ! is_array( $filter_group ) ) {
				continue;
			}

			$is_first_in_group = true;

			foreach ( $filter_group as $filter ) {
				if ( ! is_array( $filter ) || ! isset( $filter['name'], $filter['condition'], $filter['value'] ) ) {
					continue;
				}

				$sql = $this->rowFragment( $filter );
				if ( null === $sql ) {
					$is_first_in_group = false;
					continue;
				}

				if ( '' === $accumulated ) {
					$accumulated = $sql;
				} elseif ( $is_first_in_group ) {
					$accumulated = '(' . $accumulated . ') OR ' . $sql;
				} else {
					$accumulated = '(' . $accumulated . ') AND ' . $sql;
				}

				$is_first_in_group = false;
			}
		}

		return $accumulated;
	}

	/**
	 * Build WHERE from UI format filters.
	 *
	 * @param array $filters UI format filter array.
	 * @return string SQL WHERE clause.
	 * @since 1.25.0
	 */
	private function buildFromUiFormat( array $filters ): string {
		$accumulated = '';

		foreach ( $filters as $filter ) {
			$sql = isset( $filter['field'] ) ? $this->rowFragment( (array) $filter ) : null;
			if ( null === $sql ) {
				continue;
			}

			$condition_logic = isset( $filter['condition_logic'] ) ? $filter['condition_logic'] : 'AND';

			if ( '' === $accumulated ) {
				$accumulated = $sql;
			} elseif ( 'OR' === $condition_logic ) {
				$accumulated = '(' . $accumulated . ') OR ' . $sql;
			} else {
				$accumulated = '(' . $accumulated . ') AND ' . $sql;
			}
		}

		return $accumulated;
	}

	/**
	 * Build the SQL of one row, in the shape the builder saves or in the flat shape.
	 *
	 * @param array $filter One row.
	 * @return string|null The row's SQL in brackets, or null when the row is incomplete or its condition is unknown.
	 * @since 1.33.0
	 */
	private function rowFragment( array $filter ) {
		if ( isset( $filter['field'] ) ) {
			if ( empty( $filter['field']['value'] ) || empty( $filter['action_condition']['value'] ) ) {
				return null;
			}

			$filter_name      = sanitize_text_field( $filter['field']['value'] );
			$filter_condition = sanitize_text_field( $filter['action_condition']['value'] );

			if ( isset( $filter['action_values']['value'] ) && is_array( $filter['action_values']['value'] ) ) {
				$filter_value = array_map(
					function ( $item ) {
						return isset( $item['id'] ) ? $item['id'] : ( isset( $item['value'] ) ? $item['value'] : $item );
					},
					$filter['action_values']['value']
				);
			} else {
				$filter_value = isset( $filter['action_values']['value'] ) ? array( $filter['action_values']['value'] ) : array();
			}
			$filter_value = array_map( 'sanitize_text_field', $filter_value );

			$full_filter = array(
				'name'            => $filter_name,
				'condition'       => $filter_condition,
				'value'           => $filter_value,
				'condition_logic' => isset( $filter['condition_logic'] ) ? $filter['condition_logic'] : 'AND',
			);
			foreach ( array( 'endDate', 'value_end', 'operator', 'timeframe', 'timeframe_value', 'timeframe_value_end', 'timeframe_unit', 'count', 'score', 'number_operator', 'number', 'number_end', 'countries', 'states', 'cities', 'postcodes', 'statuses', 'days', 'days_to', 'funnel', 'step', 'course', 'courses', 'memberships', 'prop_key', 'prop_type', 'prop_operator', 'prop_value', 'prop_value_end' ) as $extra_key ) {
				if ( isset( $filter['action_values'][ $extra_key ] ) ) {
					$full_filter[ $extra_key ] = $filter['action_values'][ $extra_key ];
				}
			}
		} elseif ( isset( $filter['name'], $filter['condition'], $filter['value'] ) ) {
			$filter_name      = sanitize_text_field( $filter['name'] );
			$filter_condition = sanitize_text_field( $filter['condition'] );
			$filter_value     = is_array( $filter['value'] )
				? array_map( 'sanitize_text_field', $filter['value'] )
				: array( sanitize_text_field( $filter['value'] ) );
			$full_filter      = $filter;
		} else {
			return null;
		}

		if ( 'segments' === $filter_name ) {
			return $this->segment_row( $filter_condition, $filter_value );
		}

		return $this->is_filter_condition( $filter_condition ) ? $this->fragment( $filter_name, $filter_condition, $filter_value, $full_filter ) : null;
	}

	/**
	 * Build the WHERE clause of a segment from its rows and its grouping.
	 *
	 * A segment saved by the grouped builder stores `logic` beside its rows:
	 * `{ version: 2, match: any|all, groups: [ { match: all|any|none, size: N }, ... ] }`.
	 * The sizes split the rows in order. Each group joins its rows with its own switch
	 * (all of them, any of them, or none of them), and the top switch joins the groups.
	 *
	 * A segment with no `logic` is an older one: its rows are joined left to right, as always.
	 * A `logic` that does not fit its rows matches nobody, so a damaged segment never reaches everybody.
	 *
	 * @param array $filters The segment's rows.
	 * @param mixed $logic The segment's grouping, or null.
	 * @return string SQL WHERE clause.
	 * @since 1.33.0
	 */
	public function whereForDefinition( array $filters, $logic = null ) {
		if ( null === $logic ) {
			return $this->buildWhereClause( $filters );
		}

		if ( '' !== $this->logicProblem( $filters, $logic ) ) {
			return self::MATCH_NOBODY;
		}

		return $this->withSegmentGuard(
			function () use ( $filters, $logic ) {
				return $this->buildFromLogic( $filters, $logic );
			}
		);
	}

	/**
	 * Build the WHERE clause of rows split into groups by a grouping that fits them.
	 *
	 * @param array $filters The segment's rows.
	 * @param array $logic The segment's grouping, already checked by logicProblem().
	 * @return string SQL WHERE clause.
	 * @since 1.33.0
	 */
	private function buildFromLogic( array $filters, array $logic ) {
		$rows   = array_values( $filters );
		$groups = array();
		$offset = 0;

		foreach ( $logic['groups'] as $group ) {
			$parts  = array();
			$broken = false;
			foreach ( array_slice( $rows, $offset, (int) $group['size'] ) as $row ) {
				// A row that cannot run matches nobody: it empties an "all" group and adds nothing to an "any" group.
				$sql     = $this->rowFragment( (array) $row );
				// The bare "match nobody" is what a row that cannot run comes back as; a row that runs is bracketed.
				$broken  = $broken || null === $sql || self::MATCH_NOBODY === $sql;
				$parts[] = null === $sql ? self::MATCH_NOBODY : $sql;
			}
			$offset += (int) $group['size'];

			if ( 'none' === $group['match'] ) {
				// "None of the rows". A broken row must not turn into "everybody", so the whole group then matches nobody.
				// IS NOT TRUE also keeps a contact whose field is empty, where a plain NOT would drop it.
				$groups[] = $broken ? '(' . self::MATCH_NOBODY . ')' : '( ( ' . implode( ' OR ', $parts ) . ' ) IS NOT TRUE )';
			} else {
				$groups[] = '(' . implode( 'any' === $group['match'] ? ' OR ' : ' AND ', $parts ) . ')';
			}
		}

		return implode( 'any' === $logic['match'] ? ' OR ' : ' AND ', $groups );
	}

	/**
	 * The kinds of field and the operators each one offers.
	 *
	 * @return array Kind of field => condition names.
	 * @since 1.33.0
	 */
	public static function operatorTable() {
		return self::$kind_operators;
	}

	/**
	 * The operators the builder offers for a field type, with their labels.
	 *
	 * @param string    $field_type The builder's field type, such as `email`, `number` or `wc_select`.
	 * @param bool|null $standard True for the standard set, false for the older one, null to decide from the installed Pro.
	 * @return array[] List of `{ value, label }`. Empty for a type with its own row layout.
	 * @since 1.33.0
	 */
	public static function operatorsFor( $field_type, $standard = null ) {
		$field_type = is_string( $field_type ) ? $field_type : '';
		if ( ! isset( self::$type_kinds[ $field_type ] ) ) {
			return array();
		}

		// The standard set needs a Pro that hands every condition to this engine.
		$table = ( null === $standard ? self::groupedBuilderAvailable() : $standard ) ? self::$kind_operators : self::$older_kind_operators;

		$labels = array(
			'contains'                               => __( 'Contains', 'mrm' ),
			'does_not_contain'                       => __( 'Does not contain', 'mrm' ),
			'starts_with'                            => __( 'Starts with', 'mrm' ),
			'ends_with'                              => __( 'Ends with', 'mrm' ),
			'does_not_start_with'                    => __( 'Does not start with', 'mrm' ),
			'does_not_end_with'                      => __( 'Does not end with', 'mrm' ),
			'are_exactly_in'                         => __( 'Is equal to', 'mrm' ),
			'are_not_in'                             => __( 'Is not equal to', 'mrm' ),
			'greater_than'                           => __( 'Greater than', 'mrm' ),
			'less_than'                              => __( 'Less than', 'mrm' ),
			'equal'                                  => __( 'Equal', 'mrm' ),
			'does_not_equal'                         => __( 'Does not equal', 'mrm' ),
			'in_the_last_days'                       => __( 'In the last', 'mrm' ),
			'not_in_the_last_days'                   => __( 'Not in the last', 'mrm' ),
			'in_the_next_days'                       => __( 'In the next', 'mrm' ),
			'more_than_days_ago'                     => __( 'More than', 'mrm' ),
			'is_empty'                               => __( 'Is empty', 'mrm' ),
			'is_not_empty'                           => __( 'Is not empty', 'mrm' ),
			'at_least'                               => __( 'At least', 'mrm' ),
			'at_most'                                => __( 'At most', 'mrm' ),
			'between_numbers'                        => __( 'Between', 'mrm' ),
			'before'                                 => __( 'Before', 'mrm' ),
			'after'                                  => __( 'After', 'mrm' ),
			'in_the_date'                            => __( 'In the date', 'mrm' ),
			'in_the_between_dates'                   => __( 'Between', 'mrm' ),
			'email_subscription_status_is_equal'     => __( 'Is equal to', 'mrm' ),
			'email_subscription_status_is_not_equal' => __( 'Does not equal to', 'mrm' ),
			'groups_includes_in'                     => __( 'Included in', 'mrm' ),
			'groups_does_not_include_in'             => __( 'Not included in', 'mrm' ),
			'custom_field_includes_in'               => __( 'Included in', 'mrm' ),
			'custom_field_does_not_include_in'       => __( 'Not included in', 'mrm' ),
			'is_exist'                               => __( 'Yes', 'mrm' ),
			'is_not_exist'                           => __( 'No', 'mrm' ),
			'wc_select_field_includes_in'            => __( 'Included in', 'mrm' ),
			'wc_select_field_does_not_include_in'    => __( 'Not included in', 'mrm' ),
			'pick_any_of'                            => __( 'Any of', 'mrm' ),
			'pick_all_of'                            => __( 'All of', 'mrm' ),
			'pick_none_of'                           => __( 'None of', 'mrm' ),
		);

		// A Segment row reads as a sentence: "Segment is in any of …".
		if ( 'segment' === self::$type_kinds[ $field_type ] ) {
			$labels['pick_any_of']  = __( 'Is in any of', 'mrm' );
			$labels['pick_none_of'] = __( 'Is in none of', 'mrm' );
		}

		$operators = array();
		foreach ( $table[ self::$type_kinds[ $field_type ] ] as $name ) {
			$operators[] = array(
				'value' => $name,
				'label' => isset( $labels[ $name ] ) ? $labels[ $name ] : $name,
			);
		}

		return $operators;
	}

	/**
	 * Add each field's operator list to the field types the builder is given.
	 *
	 * @param array $field_types Group name => list of fields, each with a `type`.
	 * @return array The same groups, each field with `operators`.
	 * @since 1.33.0
	 */
	public static function withOperators( array $field_types ) {
		foreach ( $field_types as $group => $fields ) {
			if ( ! is_array( $fields ) ) {
				continue;
			}
			foreach ( $fields as $key => $field ) {
				if ( is_array( $field ) && isset( $field['value'] ) ) {
					$operators = self::operatorsFor( isset( $field['type'] ) ? $field['type'] : '' );
					// A field may offer fewer operators than its type.
					if ( ! empty( $field['only_operators'] ) ) {
						$only = (array) $field['only_operators'];
						// "In the next" looks ahead, so only a field that names it gets it.
						if ( in_array( 'in_the_next_days', $only, true ) ) {
							$operators[] = array(
								'value' => 'in_the_next_days',
								'label' => __( 'In the next', 'mrm' ),
							);
						}
						$operators = array_values(
							array_filter(
								$operators,
								function ( $operator ) use ( $only ) {
									return in_array( $operator['value'], $only, true );
								}
							)
						);
					}
					// Ranks customers against each other, so only the fields it can rank name it.
					if ( isset( self::TOP_PERCENT_COLUMNS[ $field['value'] ] ) && self::groupedBuilderAvailable() ) {
						$operators[] = array(
							'value' => 'top_percent',
							'label' => __( 'In the top (%)', 'mrm' ),
						);
					}
					$field_types[ $group ][ $key ]['operators'] = $operators;
				}
			}
		}

		return $field_types;
	}

	/**
	 * Keep only the known parts of a grouping that came from a request.
	 *
	 * The result is not yet known to fit its rows: pass it to logicProblem() or validateFilters().
	 *
	 * @param mixed $logic The grouping as sent.
	 * @return array|null The cleaned grouping, or null when none was sent.
	 * @since 1.33.0
	 */
	public static function cleanLogic( $logic ) {
		if ( null === $logic || '' === $logic ) {
			return null;
		}

		$groups = array();
		foreach ( is_array( $logic ) && isset( $logic['groups'] ) && is_array( $logic['groups'] ) ? $logic['groups'] : array() as $group ) {
			$groups[] = array(
				'match' => is_array( $group ) && isset( $group['match'] ) && is_scalar( $group['match'] ) ? sanitize_key( $group['match'] ) : '',
				'size'  => is_array( $group ) && isset( $group['size'] ) && is_numeric( $group['size'] ) ? $group['size'] + 0 : 0,
			);
		}

		return array(
			'version' => is_array( $logic ) && isset( $logic['version'] ) && is_numeric( $logic['version'] ) ? (int) $logic['version'] : 0,
			'match'   => is_array( $logic ) && isset( $logic['match'] ) && is_scalar( $logic['match'] ) ? sanitize_key( $logic['match'] ) : '',
			'groups'  => $groups,
		);
	}

	/**
	 * Whether the builder may offer groups with their own switches.
	 *
	 * Pro counts and lists segments. Until the installed Pro passes a segment's grouping to this
	 * engine, a grouped segment would be counted by the old rule, so the builder keeps its old shape.
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	public static function groupedBuilderAvailable() {
		$pro = 'MailMintPro\\Mint\\Internal\\Admin\\Segmentation\\FilterSegmentContacts';

		return ! class_exists( $pro ) || ( method_exists( $pro, 'supports_grouped_logic' ) && $pro::supports_grouped_logic() );
	}

	/**
	 * What is wrong with a segment's grouping, in words the user can act on.
	 *
	 * @param array $filters The segment's rows.
	 * @param mixed $logic The segment's grouping.
	 * @return string The problem, or empty when the grouping fits the rows.
	 * @since 1.33.0
	 */
	public function logicProblem( array $filters, $logic ) {
		$problem = __( 'The groups of this segment do not fit its rows. Open the segment and save it again.', 'mrm' );

		if ( ! is_array( $logic ) || ! isset( $logic['version'], $logic['match'], $logic['groups'] ) || 2 !== (int) $logic['version'] || ! in_array( $logic['match'], array( 'any', 'all' ), true ) || ! is_array( $logic['groups'] ) ) {
			return $problem;
		}

		$groups = count( $logic['groups'] );
		if ( $groups < 1 || $groups > self::MAX_GROUPS ) {
			/* translators: %d: The largest number of groups a segment may have. */
			return sprintf( __( 'A segment can have from 1 to %d groups.', 'mrm' ), self::MAX_GROUPS );
		}

		$rows = 0;
		foreach ( $logic['groups'] as $group ) {
			if ( ! is_array( $group ) || ! isset( $group['match'], $group['size'] ) || ! in_array( $group['match'], array( 'any', 'all', 'none' ), true ) || ! is_numeric( $group['size'] ) || (int) $group['size'] != $group['size'] ) { // phpcs:ignore Universal.Operators.StrictComparisons -- a whole number sent as text is fine.
				return $problem;
			}
			if ( (int) $group['size'] < 1 || (int) $group['size'] > self::MAX_GROUP_ROWS ) {
				/* translators: %d: The largest number of rows a group may have. */
				return sprintf( __( 'A group can have from 1 to %d rows.', 'mrm' ), self::MAX_GROUP_ROWS );
			}
			$rows += (int) $group['size'];
		}

		return count( $filters ) === $rows ? '' : $problem;
	}

	/**
	 * Build WHERE from flat prepared format.
	 *
	 * @param array $filters Flat prepared filters.
	 * @return string SQL WHERE clause.
	 * @since 1.25.0
	 */
	private function buildFromFlatFormat( array $filters ): string {
		$accumulated = '';

		foreach ( $filters as $filter ) {
			if ( ! isset( $filter['name'], $filter['condition'], $filter['value'] ) ) {
				continue;
			}

			$sql = $this->rowFragment( (array) $filter );
			if ( null === $sql ) {
				continue;
			}

			$condition_logic = isset( $filter['condition_logic'] ) ? $filter['condition_logic'] : 'AND';

			if ( '' === $accumulated ) {
				$accumulated = $sql;
			} elseif ( 'OR' === $condition_logic ) {
				$accumulated = '(' . $accumulated . ') OR ' . $sql;
			} else {
				$accumulated = '(' . $accumulated . ') AND ' . $sql;
			}
		}

		return $accumulated;
	}

	/**
	 * Check whether a filter condition is a known filter operator.
	 *
	 * @param string $filter_condition Filter condition name.
	 * @return bool
	 * @since 1.31.5
	 */
	private function is_filter_condition( $filter_condition ) {
		return is_string( $filter_condition ) && isset( $this->conditions()[ $filter_condition ] );
	}

	/**
	 * Every condition the engine can run: condition name => callable.
	 *
	 * Built in conditions come first. A condition registered through the
	 * `mailmint_segment_conditions` filter is added only when its name is not built in,
	 * so a plugin can add conditions but never replace one.
	 *
	 * @return array
	 * @since 1.33.0
	 */
	public function conditions() {
		$conditions = array();

		foreach ( self::$filter_conditions as $name ) {
			if ( method_exists( $this, $name ) ) {
				$conditions[ $name ] = array( $this, $name );
			}
		}

		foreach ( $this->registered_conditions() as $name => $condition ) {
			$conditions[ $name ] = $condition['callback'];
		}

		return $conditions;
	}

	/**
	 * Read and check the conditions other plugins registered.
	 *
	 * @return array Condition name => array( 'callback' => callable, 'fields' => string[] ).
	 * @since 1.33.0
	 */
	private function registered_conditions() {
		if ( null !== $this->registered_conditions ) {
			return $this->registered_conditions;
		}

		/**
		 * Register extra segment conditions.
		 *
		 * Each entry is `condition_name => callable`, or
		 * `condition_name => array( 'callback' => callable, 'fields' => array( 'field_name', ... ) )`
		 * when the condition works on fields the engine does not already know.
		 *
		 * The callable is called as `( string $field, array $values, array $filter )` and returns one
		 * SQL fragment on `mint_contacts AS c1`. It must bind its own values with `$wpdb->prepare()`:
		 * the engine does not escape what it returns. A name that matches a built in condition is ignored.
		 *
		 * @param array $conditions Registered conditions.
		 * @since 1.33.0
		 */
		$entries    = apply_filters( 'mailmint_segment_conditions', array() );
		$registered = array();

		foreach ( is_array( $entries ) ? $entries : array() as $name => $entry ) {
			$callback = is_array( $entry ) && isset( $entry['callback'] ) ? $entry['callback'] : $entry;

			if ( ! is_string( $name ) || '' === $name || in_array( $name, self::$filter_conditions, true ) || ! is_callable( $callback ) ) {
				continue;
			}

			$registered[ $name ] = array(
				'callback' => $callback,
				'fields'   => is_array( $entry ) && isset( $entry['fields'] ) && is_array( $entry['fields'] ) ? array_filter( $entry['fields'], 'is_string' ) : array(),
			);
		}

		$this->registered_conditions = $registered;

		return $registered;
	}

	/**
	 * Every field name a saved segment may use.
	 *
	 * Built in fields count as known even when their plugin (WooCommerce, EDD) is not active,
	 * so an old segment can always be saved again.
	 *
	 * @return array
	 * @since 1.33.0
	 */
	public function knownFields() {
		$fields = self::$builtin_fields;

		foreach ( (array) CustomFieldModel::get_custom_fields_to_segment() as $custom_field ) {
			if ( ! empty( $custom_field['value'] ) ) {
				$fields[] = $custom_field['value'];
			}
		}

		foreach ( $this->registered_conditions() as $condition ) {
			$fields = array_merge( $fields, $condition['fields'] );
		}

		if ( self::segmentRowAvailable() ) {
			$fields[] = 'segments';
		}

		return array_values( array_unique( $fields ) );
	}

	/**
	 * Whether a segment may use other segments as a row.
	 *
	 * Segments are a Pro feature, and the installed Pro must say it runs this row through this engine.
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	public static function segmentRowAvailable() {
		$pro = 'MailMintPro\\Mint\\Internal\\Admin\\Segmentation\\FilterSegmentContacts';

		return class_exists( $pro ) && method_exists( $pro, 'supports_segment_membership' ) && $pro::supports_segment_membership() && self::groupedBuilderAvailable();
	}

	/**
	 * The segment ids a Segment row picks, or null when the row is not a Segment row.
	 *
	 * @param mixed $filter One row, in the shape the builder saves or in the flat shape.
	 * @return int[]|null
	 * @since 1.33.0
	 */
	private static function segmentPicks( $filter ) {
		if ( ! is_array( $filter ) ) {
			return null;
		}

		$field = isset( $filter['field']['value'] ) ? $filter['field']['value'] : ( isset( $filter['name'] ) ? $filter['name'] : '' );
		if ( 'segments' !== $field ) {
			return null;
		}

		$values = isset( $filter['action_values'] ) ? ( isset( $filter['action_values']['value'] ) ? $filter['action_values']['value'] : array() ) : ( isset( $filter['value'] ) ? $filter['value'] : array() );
		$ids    = array();
		foreach ( (array) $values as $value ) {
			$value = is_array( $value ) ? ( isset( $value['id'] ) ? $value['id'] : ( isset( $value['value'] ) ? $value['value'] : 0 ) ) : $value;
			$ids[] = is_scalar( $value ) ? absint( $value ) : 0;
		}

		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * What is wrong with the Segment rows of a definition about to be saved or previewed.
	 *
	 * Each row must pick from 1 to MAX_SEGMENT_PICKS segments with "any of" or "none of", and the segments
	 * may not loop or chain deeper than MAX_SEGMENT_DEPTH. The check looks down through the picked segments
	 * and, when the id of the segment being saved is known, up through the segments that already use it.
	 *
	 * @param array $filters The rows.
	 * @param int   $segment_id The id of the segment being saved, 0 when it has none yet.
	 * @return \WP_Error|null Status 422, or null when the rows are fine.
	 * @since 1.33.0
	 */
	public function segmentRowsProblem( array $filters, $segment_id = 0 ) {
		$segment_id = absint( $segment_id );
		$picks      = array();

		foreach ( $filters as $filter ) {
			$ids = self::segmentPicks( $filter );
			if ( null === $ids ) {
				continue;
			}

			$condition = isset( $filter['action_condition']['value'] ) ? $filter['action_condition']['value'] : ( isset( $filter['condition'] ) ? $filter['condition'] : '' );
			if ( ! in_array( $condition, self::$kind_operators['segment'], true ) ) {
				return new \WP_Error( 'mint_segment_unknown_condition', __( 'A Segment row can only be "is in any of" or "is in none of".', 'mrm' ), array( 'status' => 422 ) );
			}
			if ( ! $ids ) {
				return new \WP_Error( 'segment_row_empty', __( 'Pick at least one segment in each Segment row.', 'mrm' ), array( 'status' => 422 ) );
			}
			if ( count( $ids ) > self::MAX_SEGMENT_PICKS ) {
				/* translators: %d: The most segments one row may pick. */
				return new \WP_Error( 'segment_row_too_many', sprintf( __( 'A Segment row can pick at most %d segments.', 'mrm' ), self::MAX_SEGMENT_PICKS ), array( 'status' => 422 ) );
			}

			$picks = array_merge( $picks, $ids );
		}

		if ( ! $picks ) {
			return null;
		}

		// Every saved segment and the segments it picks, with this one's new rows in place of its stored ones.
		$graph            = $this->segmentGraph();
		$titles           = $graph['titles'];
		$edges            = $graph['edges'];
		$edges[ $segment_id ] = array_values( array_unique( $picks ) );
		$titles[ $segment_id ] = $segment_id && isset( $titles[ $segment_id ] ) ? $titles[ $segment_id ] : __( 'this segment', 'mrm' );

		$down = $this->segmentPath( $edges, $segment_id, array(), false );
		$up   = $segment_id ? $this->segmentPath( $edges, $segment_id, array(), true ) : array( 'loop' => false, 'path' => array( $segment_id ) );
		$loop = $down['loop'] ? $down : ( $up['loop'] ? $up : null );

		if ( null === $loop && count( $up['path'] ) + count( $down['path'] ) - 2 <= self::MAX_SEGMENT_DEPTH ) {
			return null;
		}

		$chain = null !== $loop ? $loop['path'] : array_merge( array_reverse( array_slice( $up['path'], 1 ) ), $down['path'] );
		$names = array();
		foreach ( $chain as $id ) {
			$names[] = isset( $titles[ $id ] ) ? $titles[ $id ] : '#' . $id;
		}

		$message = null !== $loop
			/* translators: %s: The segments in the loop, in order. */
			? __( 'These segments would use each other in a loop: %s', 'mrm' )
			/* translators: %1$d: How many segments deep a chain may go. %2$s: The segments in the chain, in order. */
			: sprintf( __( 'Segments can use other segments at most %1$d deep. This chain is too long: %2$s', 'mrm' ), self::MAX_SEGMENT_DEPTH, '%s' );

		return new \WP_Error( 'segment_chain_too_deep', sprintf( $message, implode( ' → ', $names ) ), array( 'status' => 422 ) );
	}

	/**
	 * Every saved segment's title and the segments its Segment rows pick.
	 *
	 * @return array `titles` id => title, `edges` id => picked ids (only segments with Segment rows).
	 * @since 1.33.0
	 */
	private function segmentGraph() {
		global $wpdb;

		// shortcut: reads every segment once per save, fine for the tens of segments sites have; cache it if a site holds thousands.
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT id, title, data FROM %i WHERE type = %s', $wpdb->prefix . 'mint_contact_groups', 'segments' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$titles = array();
		$edges  = array();

		foreach ( (array) $rows as $row ) {
			$id            = (int) $row['id'];
			$titles[ $id ] = $row['title'];
			// Arrays only: stored filters must never build an object.
			$data = is_serialized( $row['data'] ) ? unserialize( $row['data'], array( 'allowed_classes' => false ) ) : array(); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize

			foreach ( is_array( $data ) && isset( $data['filters'] ) && is_array( $data['filters'] ) ? $data['filters'] : array() as $filter ) {
				$ids = self::segmentPicks( $filter );
				if ( $ids ) {
					$edges[ $id ] = array_values( array_unique( array_merge( isset( $edges[ $id ] ) ? $edges[ $id ] : array(), $ids ) ) );
				}
			}
		}

		return array(
			'titles' => $titles,
			'edges'  => $edges,
		);
	}

	/**
	 * The longest chain from a segment, down through what it picks or up through what picks it.
	 *
	 * @param array $edges id => picked ids.
	 * @param int   $id Where to start.
	 * @param int[] $path The chain so far, not holding $id.
	 * @param bool  $up True to walk up.
	 * @return array `path` from $id outward, and `loop` true when the walk came back to a segment on it.
	 * @since 1.33.0
	 */
	private function segmentPath( array $edges, $id, array $path, $up ) {
		$path[] = $id;
		$best   = array(
			'loop' => false,
			'path' => array( $id ),
		);

		$next = array();
		if ( $up ) {
			foreach ( $edges as $parent => $children ) {
				if ( in_array( $id, $children, true ) ) {
					$next[] = $parent;
				}
			}
		} else {
			$next = isset( $edges[ $id ] ) ? $edges[ $id ] : array();
		}

		foreach ( $next as $other ) {
			if ( in_array( $other, $path, true ) ) {
				// Name the loop from where it starts again.
				$loop = array_slice( $path, array_search( $other, $path, true ) );
				$loop[] = $other;

				return array(
					'loop' => true,
					'path' => $up ? array_reverse( $loop ) : $loop,
				);
			}

			$found = $this->segmentPath( $edges, $other, $path, $up );
			if ( $found['loop'] ) {
				return $found;
			}
			if ( count( $found['path'] ) + 1 > count( $best['path'] ) ) {
				$best['path'] = array_merge( array( $id ), $found['path'] );
			}
		}

		return $best;
	}

	/**
	 * Check that a segment only uses fields and conditions the engine knows.
	 *
	 * @param array $filters Filter rows as the builder stores them.
	 * @param mixed $logic The grouping, or null.
	 * @param int   $segment_id The id of the segment being saved, 0 when new. Used to check Segment rows up the chain.
	 * @return true|\WP_Error Status 422 naming the first unknown field or condition.
	 * @since 1.33.0
	 */
	public function validateFilters( array $filters, $logic = null, $segment_id = 0 ) {
		foreach ( $filters as $filter ) {
			if ( null !== self::segmentPicks( $filter ) && ! self::segmentRowAvailable() ) {
				return new \WP_Error( 'segment_not_available', __( 'Using a segment inside another segment needs an up to date Mail Mint Pro.', 'mrm' ), array( 'status' => 422 ) );
			}
		}

		$problem = $this->segmentRowsProblem( $filters, $segment_id );
		if ( null !== $problem ) {
			return $problem;
		}

		if ( null !== $logic ) {
			$problem = $this->logicProblem( $filters, $logic );
			if ( '' !== $problem ) {
				return new \WP_Error( 'mint_segment_invalid_logic', $problem, array( 'status' => 422 ) );
			}
		}

		$fields     = array_flip( $this->knownFields() );
		$conditions = $this->conditions();

		foreach ( $filters as $filter ) {
			$field     = isset( $filter['field']['value'] ) ? $filter['field']['value'] : ( isset( $filter['name'] ) ? $filter['name'] : '' );
			$condition = isset( $filter['action_condition']['value'] ) ? $filter['action_condition']['value'] : ( isset( $filter['condition'] ) ? $filter['condition'] : '' );
			$field     = is_string( $field ) ? sanitize_text_field( $field ) : '';
			$condition = is_string( $condition ) ? sanitize_text_field( $condition ) : '';

			if ( '' !== $field && ! isset( $fields[ $field ] ) ) {
				/* translators: %s: The unknown field name. */
				return new \WP_Error( 'mint_segment_unknown_field', sprintf( __( 'This segment uses a field that is not available: %s', 'mrm' ), $field ), array( 'status' => 422 ) );
			}

			if ( '' !== $condition && ! isset( $conditions[ $condition ] ) ) {
				/* translators: %s: The unknown condition name. */
				return new \WP_Error( 'mint_segment_unknown_condition', sprintf( __( 'This segment uses a condition that is not available: %s', 'mrm' ), $condition ), array( 'status' => 422 ) );
			}

			if ( isset( self::MEMBERSHIP_DATES[ $field ] ) && '' !== $condition ) {
				if ( ! self::membershipFiltersAvailable() ) {
					return new \WP_Error( 'membership_filters_not_available', __( 'This membership condition needs WooCommerce and an up to date Mail Mint Pro.', 'mrm' ), array( 'status' => 422 ) );
				}
				$settings = isset( $filter['action_values'] ) && is_array( $filter['action_values'] ) ? $filter['action_values'] : $filter;
				if ( null === $this->date_bounds( self::MEMBERSHIP_DATES[ $field ][1], $condition, isset( $settings['value'] ) ? (array) $settings['value'] : array(), $settings ) ) {
					return new \WP_Error( 'mint_segment_invalid_membership', __( 'Membership date: check the date or the number of days. "In the next" takes 1 to 365 days, the others 1 to 3650.', 'mrm' ), array( 'status' => 422 ) );
				}
				continue;
			}

			if ( isset( self::LEARNDASH_DATES[ $field ] ) && '' !== $condition ) {
				if ( ! self::learndashFiltersAvailable() ) {
					return new \WP_Error( 'learndash_filters_not_available', __( 'This LearnDash condition needs an up to date Mail Mint Pro.', 'mrm' ), array( 'status' => 422 ) );
				}
				$off = $this->pluginOffError( 'LearnDash', 'LEARNDASH_VERSION' );
				if ( $off ) {
					return $off;
				}
				$settings = isset( $filter['action_values'] ) && is_array( $filter['action_values'] ) ? $filter['action_values'] : $filter;
				if ( null === $this->date_bounds( self::LEARNDASH_DATES[ $field ], $condition, isset( $settings['value'] ) ? (array) $settings['value'] : array(), $settings ) || null === $this->tutor_date_courses( $settings ) ) {
					return new \WP_Error( 'mint_segment_invalid_learndash', __( 'Enrollment Date: check the date or the number of days, and pick up to 50 courses. "In the next" takes 1 to 365 days, the others 1 to 3650.', 'mrm' ), array( 'status' => 422 ) );
				}
				continue;
			}

			if ( isset( self::MEMBERPRESS_DATES[ $field ] ) && '' !== $condition ) {
				if ( ! self::memberpressFiltersAvailable() ) {
					return new \WP_Error( 'memberpress_filters_not_available', __( 'This MemberPress condition needs an up to date Mail Mint Pro.', 'mrm' ), array( 'status' => 422 ) );
				}
				$off = $this->pluginOffError( 'MemberPress', 'MEPR_VERSION' );
				if ( $off ) {
					return $off;
				}
				$settings = isset( $filter['action_values'] ) && is_array( $filter['action_values'] ) ? $filter['action_values'] : $filter;
				if ( null === $this->date_bounds( self::MEMBERPRESS_DATES[ $field ], $condition, isset( $settings['value'] ) ? (array) $settings['value'] : array(), $settings ) || null === $this->memberpress_memberships( $settings ) ) {
					return new \WP_Error( 'mint_segment_invalid_memberpress', __( 'MemberPress Expiry Date: check the date or the number of days, and pick up to 50 memberships. "In the next" takes 1 to 365 days, the others 1 to 3650.', 'mrm' ), array( 'status' => 422 ) );
				}
				continue;
			}

			if ( isset( self::LIFTER_DATES[ $field ] ) && '' !== $condition ) {
				if ( ! self::lifterFiltersAvailable() ) {
					return new \WP_Error( 'lifter_filters_not_available', __( 'This LifterLMS condition needs an up to date Mail Mint Pro.', 'mrm' ), array( 'status' => 422 ) );
				}
				$off = $this->pluginOffError( 'LifterLMS', 'LLMS_VERSION' );
				if ( $off ) {
					return $off;
				}
				$settings = isset( $filter['action_values'] ) && is_array( $filter['action_values'] ) ? $filter['action_values'] : $filter;
				if ( null === $this->date_bounds( self::LIFTER_DATES[ $field ], $condition, isset( $settings['value'] ) ? (array) $settings['value'] : array(), $settings ) || null === $this->tutor_date_courses( $settings ) ) {
					return new \WP_Error( 'mint_segment_invalid_lifter', __( 'Enrollment Date: check the date or the number of days, and pick up to 50 courses. "In the next" takes 1 to 365 days, the others 1 to 3650.', 'mrm' ), array( 'status' => 422 ) );
				}
				continue;
			}

			if ( isset( self::TUTOR_DATES[ $field ] ) && '' !== $condition ) {
				if ( ! self::tutorFiltersAvailable() ) {
					return new \WP_Error( 'tutor_filters_not_available', __( 'This Tutor LMS condition needs an up to date Mail Mint Pro.', 'mrm' ), array( 'status' => 422 ) );
				}
				$off = $this->pluginOffError( 'Tutor LMS', 'TUTOR_VERSION' );
				if ( $off ) {
					return $off;
				}
				$settings = isset( $filter['action_values'] ) && is_array( $filter['action_values'] ) ? $filter['action_values'] : $filter;
				if ( null === $this->date_bounds( self::TUTOR_DATES[ $field ], $condition, isset( $settings['value'] ) ? (array) $settings['value'] : array(), $settings ) || null === $this->tutor_date_courses( $settings ) ) {
					return new \WP_Error( 'mint_segment_invalid_tutor', __( 'Enrollment Date: check the date or the number of days, and pick up to 50 courses. "In the next" takes 1 to 365 days, the others 1 to 3650.', 'mrm' ), array( 'status' => 422 ) );
				}
				continue;
			}

			if ( isset( self::PREDICTION_DATES[ $field ] ) && '' !== $condition ) {
				if ( ! self::predictionFiltersAvailable() ) {
					return new \WP_Error( 'prediction_filters_not_available', __( 'This prediction condition needs WooCommerce and an up to date Mail Mint Pro.', 'mrm' ), array( 'status' => 422 ) );
				}
				$settings = isset( $filter['action_values'] ) && is_array( $filter['action_values'] ) ? $filter['action_values'] : $filter;
				if ( null === $this->prediction_date_bounds( $field, $condition, isset( $settings['value'] ) ? (array) $settings['value'] : array(), $settings ) ) {
					return new \WP_Error( 'mint_segment_invalid_prediction', __( 'Expected Next Order Date: check the date or the number of days. "In the next" takes 1 to 365 days, the others 1 to 3650.', 'mrm' ), array( 'status' => 422 ) );
				}
				continue;
			}

			if ( isset( self::SUBSCRIPTION_DATES[ $field ] ) && '' !== $condition ) {
				if ( ! self::subscriptionFiltersAvailable() ) {
					return new \WP_Error( 'subscription_filters_not_available', __( 'This subscription condition needs WooCommerce and an up to date Mail Mint Pro.', 'mrm' ), array( 'status' => 422 ) );
				}
				$settings = isset( $filter['action_values'] ) && is_array( $filter['action_values'] ) ? $filter['action_values'] : $filter;
				if ( null === $this->subscription_date_bounds( $field, $condition, isset( $settings['value'] ) ? (array) $settings['value'] : array(), $settings ) ) {
					return new \WP_Error( 'mint_segment_invalid_subscription', __( 'Subscription date: check the date or the number of days. "In the next" takes 1 to 365 days, the others 1 to 3650.', 'mrm' ), array( 'status' => 422 ) );
				}
				continue;
			}

			// A number operator needs a number, and a range needs its two ends in order.
			if ( in_array( $condition, self::$kind_operators['number'], true ) ) {
				$settings = isset( $filter['action_values'] ) && is_array( $filter['action_values'] ) ? $filter['action_values'] : $filter;
				$value    = isset( $settings['value'] ) ? $settings['value'] : '';
				$value    = is_array( $value ) ? reset( $value ) : $value;
				$value    = is_array( $value ) ? ( isset( $value['value'] ) ? $value['value'] : '' ) : $value;
				$end      = isset( $settings['value_end'] ) ? $settings['value_end'] : '';

				if ( ! is_numeric( $value ) || ( 'between_numbers' === $condition && ! is_numeric( $end ) ) ) {
					return new \WP_Error( 'mint_segment_invalid_number', __( 'A number condition needs a number. Check the value you entered.', 'mrm' ), array( 'status' => 422 ) );
				}
				if ( 'between_numbers' === $condition && (float) $value > (float) $end ) {
					return new \WP_Error( 'mint_segment_invalid_number', __( 'In a "between" condition the first number cannot be larger than the second.', 'mrm' ), array( 'status' => 422 ) );
				}
			}

			if ( 'top_percent' === $condition ) {
				$settings = isset( $filter['action_values'] ) && is_array( $filter['action_values'] ) ? $filter['action_values'] : $filter;
				$percent  = isset( $settings['value'] ) ? $settings['value'] : '';
				$percent  = is_array( $percent ) ? reset( $percent ) : $percent;
				// The AI tool sends a pick, `{ id, value, label }`, where the builder sends the number.
				$percent = is_array( $percent ) ? ( isset( $percent['value'] ) ? $percent['value'] : '' ) : $percent;
				if ( ! self::is_percent( $percent ) || self::has_totals_range( $field, $settings ) ) {
					return new \WP_Error( 'mint_segment_invalid_percent', __( '"In the top" takes a whole number from 1 to 99, over all time.', 'mrm' ), array( 'status' => 422 ) );
				}
			}

			// A relative date needs a whole number of days.
			if ( in_array( $condition, array( 'in_the_last_days', 'not_in_the_last_days', 'more_than_days_ago' ), true ) ) {
				$settings = isset( $filter['action_values'] ) && is_array( $filter['action_values'] ) ? $filter['action_values'] : $filter;
				$days     = isset( $settings['value'] ) ? $settings['value'] : '';
				$days     = is_array( $days ) ? reset( $days ) : $days;
				// The AI tool sends a pick, `{ id, value, label }`, where the builder sends the number.
				$days = is_array( $days ) && isset( $days['value'] ) ? $days['value'] : $days;

				if ( ! is_scalar( $days ) || ! ctype_digit( (string) $days ) || (int) $days < 1 || (int) $days > 3650 ) {
					return new \WP_Error( 'mint_segment_invalid_days', __( 'Enter a whole number of days from 1 to 3650.', 'mrm' ), array( 'status' => 422 ) );
				}
			}

			$settings = isset( $filter['action_values'] ) && is_array( $filter['action_values'] ) ? $filter['action_values'] : $filter;
			if ( self::has_totals_range( $field, $settings ) ) {
				if ( ! self::purchaseFiltersAvailable() ) {
					return new \WP_Error( 'purchase_filters_not_available', __( 'This purchase condition needs an up to date Mail Mint Pro.', 'mrm' ), array( 'status' => 422 ) );
				}
				if ( null === $this->purchase_window( $settings ) ) {
					return new \WP_Error( 'mint_segment_invalid_purchase', __( 'Check the time range. The number must be a whole number from 1 to 3650, each date must be a real date, and the end date cannot be before the start date.', 'mrm' ), array( 'status' => 422 ) );
				}
			}

			if ( isset( self::BROWSE_FILTERS[ $condition ] ) ) {
				if ( ! self::browseFiltersAvailable() ) {
					return new \WP_Error( 'browse_filters_not_available', __( 'This browsing condition needs an up to date Mail Mint Pro.', 'mrm' ), array( 'status' => 422 ) );
				}

				$values = isset( $settings['value'] ) ? (array) $settings['value'] : array();
				foreach ( $values as &$value ) {
					$value = is_array( $value ) ? ( isset( $value['value'] ) ? $value['value'] : '' ) : $value;
				}
				unset( $value );

				$problem = $this->browse_row_problem( $condition, $values, $settings );
				if ( '' !== $problem ) {
					return new \WP_Error( 'mint_segment_invalid_browse', $problem, array( 'status' => 422 ) );
				}
			}

			if ( isset( self::FUNNEL_FILTERS[ $condition ] ) ) {
				if ( ! self::funnelFiltersAvailable() ) {
					return new \WP_Error( 'funnel_filters_not_available', __( 'This funnel condition needs an up to date Mail Mint Pro.', 'mrm' ), array( 'status' => 422 ) );
				}

				$values = isset( $settings['value'] ) ? (array) $settings['value'] : array();
				foreach ( $values as &$value ) {
					$value = is_array( $value ) ? ( isset( $value['value'] ) ? $value['value'] : '' ) : $value;
				}
				unset( $value );

				$problem = $this->funnel_row_problem( $condition, $values, $settings );
				if ( '' !== $problem ) {
					return new \WP_Error( 'mint_segment_invalid_funnel', $problem, array( 'status' => 422 ) );
				}
			}

			if ( isset( self::LMS_FILTERS[ $condition ] ) ) {
				if ( ! self::lmsFiltersAvailable() ) {
					return new \WP_Error( 'lms_filters_not_available', __( 'This Creator LMS condition needs an up to date Mail Mint Pro.', 'mrm' ), array( 'status' => 422 ) );
				}

				$values = isset( $settings['value'] ) ? (array) $settings['value'] : array();
				foreach ( $values as &$value ) {
					$value = is_array( $value ) ? ( isset( $value['value'] ) ? $value['value'] : '' ) : $value;
				}
				unset( $value );

				$problem = $this->lms_row_problem( $condition, $values, $settings );
				if ( '' !== $problem ) {
					return new \WP_Error( 'mint_segment_invalid_lms', $problem, array( 'status' => 422 ) );
				}
			}

			if ( isset( self::AFFILIATEWP_FILTERS[ $condition ] ) ) {
				if ( ! self::affiliatewpFiltersAvailable() ) {
					return new \WP_Error( 'affiliatewp_filters_not_available', __( 'This AffiliateWP condition needs an up to date Mail Mint Pro.', 'mrm' ), array( 'status' => 422 ) );
				}
				$off = $this->pluginOffError( 'AffiliateWP', 'AFFILIATEWP_VERSION' );
				if ( $off ) {
					return $off;
				}

				$values = isset( $settings['value'] ) ? (array) $settings['value'] : array();
				foreach ( $values as &$value ) {
					$value = is_array( $value ) ? ( isset( $value['value'] ) ? $value['value'] : '' ) : $value;
				}
				unset( $value );

				$problem = $this->affiliatewp_row_problem( $condition, $values, $settings );
				if ( '' !== $problem ) {
					return new \WP_Error( 'mint_segment_invalid_affiliatewp', $problem, array( 'status' => 422 ) );
				}
			}

			if ( isset( self::EVENT_FILTERS[ $condition ] ) ) {
				if ( ! self::eventFiltersAvailable() ) {
					return new \WP_Error( 'event_filters_not_available', __( 'This event condition needs an up to date Mail Mint Pro.', 'mrm' ), array( 'status' => 422 ) );
				}

				$values = isset( $settings['value'] ) ? (array) $settings['value'] : array();
				foreach ( $values as &$value ) {
					$value = is_array( $value ) ? ( isset( $value['value'] ) ? $value['value'] : '' ) : $value;
				}
				unset( $value );

				$problem = $this->event_row_problem( $condition, array_values( $values ), $settings );
				if ( '' !== $problem ) {
					return new \WP_Error( 'mint_segment_invalid_event', $problem, array( 'status' => 422 ) );
				}
			}

			if ( isset( self::LEARNDASH_FILTERS[ $condition ] ) ) {
				if ( ! self::learndashFiltersAvailable() ) {
					return new \WP_Error( 'learndash_filters_not_available', __( 'This LearnDash condition needs an up to date Mail Mint Pro.', 'mrm' ), array( 'status' => 422 ) );
				}
				$off = $this->pluginOffError( 'LearnDash', 'LEARNDASH_VERSION' );
				if ( $off ) {
					return $off;
				}

				$values = isset( $settings['value'] ) ? (array) $settings['value'] : array();
				foreach ( $values as &$value ) {
					$value = is_array( $value ) ? ( isset( $value['value'] ) ? $value['value'] : '' ) : $value;
				}
				unset( $value );

				$problem = $this->learndash_row_problem( $condition, $values, $settings );
				if ( '' !== $problem ) {
					return new \WP_Error( 'mint_segment_invalid_learndash', $problem, array( 'status' => 422 ) );
				}
			}

			if ( isset( self::MEMBERPRESS_FILTERS[ $condition ] ) ) {
				if ( ! self::memberpressFiltersAvailable() ) {
					return new \WP_Error( 'memberpress_filters_not_available', __( 'This MemberPress condition needs an up to date Mail Mint Pro.', 'mrm' ), array( 'status' => 422 ) );
				}
				$off = $this->pluginOffError( 'MemberPress', 'MEPR_VERSION' );
				if ( $off ) {
					return $off;
				}

				$values = isset( $settings['value'] ) ? (array) $settings['value'] : array();
				foreach ( $values as &$value ) {
					$value = is_array( $value ) ? ( isset( $value['value'] ) ? $value['value'] : '' ) : $value;
				}
				unset( $value );

				$problem = $this->memberpress_row_problem( $condition, $values, $settings );
				if ( '' !== $problem ) {
					return new \WP_Error( 'mint_segment_invalid_memberpress', $problem, array( 'status' => 422 ) );
				}
			}

			if ( isset( self::LIFTER_FILTERS[ $condition ] ) ) {
				if ( ! self::lifterFiltersAvailable() ) {
					return new \WP_Error( 'lifter_filters_not_available', __( 'This LifterLMS condition needs an up to date Mail Mint Pro.', 'mrm' ), array( 'status' => 422 ) );
				}
				$off = $this->pluginOffError( 'LifterLMS', 'LLMS_VERSION' );
				if ( $off ) {
					return $off;
				}

				$values = isset( $settings['value'] ) ? (array) $settings['value'] : array();
				foreach ( $values as &$value ) {
					$value = is_array( $value ) ? ( isset( $value['value'] ) ? $value['value'] : '' ) : $value;
				}
				unset( $value );

				$problem = $this->lifter_row_problem( $condition, $values, $settings );
				if ( '' !== $problem ) {
					return new \WP_Error( 'mint_segment_invalid_lifter', $problem, array( 'status' => 422 ) );
				}
			}

			if ( isset( self::TUTOR_FILTERS[ $condition ] ) ) {
				if ( ! self::tutorFiltersAvailable() ) {
					return new \WP_Error( 'tutor_filters_not_available', __( 'This Tutor LMS condition needs an up to date Mail Mint Pro.', 'mrm' ), array( 'status' => 422 ) );
				}
				$off = $this->pluginOffError( 'Tutor LMS', 'TUTOR_VERSION' );
				if ( $off ) {
					return $off;
				}

				$values = isset( $settings['value'] ) ? (array) $settings['value'] : array();
				foreach ( $values as &$value ) {
					$value = is_array( $value ) ? ( isset( $value['value'] ) ? $value['value'] : '' ) : $value;
				}
				unset( $value );

				$problem = $this->tutor_row_problem( $condition, $values, $settings );
				if ( '' !== $problem ) {
					return new \WP_Error( 'mint_segment_invalid_tutor', $problem, array( 'status' => 422 ) );
				}
			}

			if ( isset( self::AUTOMATION_FILTERS[ $condition ] ) ) {
				if ( ! self::automationFiltersAvailable() ) {
					return new \WP_Error( 'automation_filters_not_available', __( 'This automation condition needs an up to date Mail Mint Pro.', 'mrm' ), array( 'status' => 422 ) );
				}

				$values = isset( $settings['value'] ) ? (array) $settings['value'] : array();
				foreach ( $values as &$value ) {
					$value = is_array( $value ) ? ( isset( $value['value'] ) ? $value['value'] : '' ) : $value;
				}
				unset( $value );

				$problem = $this->automation_row_problem( $condition, $values, $settings );
				if ( '' !== $problem ) {
					return new \WP_Error( 'mint_segment_invalid_automation', $problem, array( 'status' => 422 ) );
				}
			}

			if ( isset( self::REVIEW_FILTERS[ $condition ] ) ) {
				if ( ! self::reviewFiltersAvailable() ) {
					return new \WP_Error( 'review_filters_not_available', __( 'This review condition needs an up to date Mail Mint Pro.', 'mrm' ), array( 'status' => 422 ) );
				}

				$values = isset( $settings['value'] ) ? (array) $settings['value'] : array();
				foreach ( $values as &$value ) {
					$value = is_array( $value ) ? ( isset( $value['value'] ) ? $value['value'] : '' ) : $value;
				}
				unset( $value );

				$problem = $this->review_row_problem( $condition, $values, $settings );
				if ( '' !== $problem ) {
					return new \WP_Error( 'mint_segment_invalid_review', $problem, array( 'status' => 422 ) );
				}
			}

			if ( isset( self::SUBSCRIPTION_FILTERS[ $condition ] ) ) {
				if ( ! self::subscriptionFiltersAvailable() ) {
					return new \WP_Error( 'subscription_filters_not_available', __( 'This subscription condition needs WooCommerce and an up to date Mail Mint Pro.', 'mrm' ), array( 'status' => 422 ) );
				}

				$values = isset( $settings['value'] ) ? (array) $settings['value'] : array();
				foreach ( $values as &$value ) {
					$value = is_array( $value ) ? ( isset( $value['value'] ) ? $value['value'] : '' ) : $value;
				}
				unset( $value );

				$problem = $this->subscription_row_problem( $condition, $values, $settings );
				if ( '' !== $problem ) {
					return new \WP_Error( 'mint_segment_invalid_subscription', $problem, array( 'status' => 422 ) );
				}
			}

			if ( isset( self::RFM_FILTERS[ $condition ] ) || 'wc_rfm_score' === $condition ) {
				if ( ! self::rfmFiltersAvailable() ) {
					return new \WP_Error( 'rfm_filters_not_available', __( 'This RFM condition needs WooCommerce and an up to date Mail Mint Pro.', 'mrm' ), array( 'status' => 422 ) );
				}

				$values = isset( $settings['value'] ) ? (array) $settings['value'] : array();
				foreach ( $values as &$value ) {
					$value = is_array( $value ) ? ( isset( $value['value'] ) ? $value['value'] : '' ) : $value;
				}
				unset( $value );

				$problem = 'wc_rfm_score' === $condition ? self::rfm_score_problem( $settings ) : self::rfm_row_problem( $values, $settings );
				if ( '' !== $problem ) {
					return new \WP_Error( 'mint_segment_invalid_rfm', $problem, array( 'status' => 422 ) );
				}
			}

			if ( isset( self::FORM_FILTERS[ $condition ] ) ) {
				if ( ! self::formFiltersAvailable() ) {
					return new \WP_Error( 'form_filters_not_available', __( 'This form condition needs an up to date Mail Mint Pro.', 'mrm' ), array( 'status' => 422 ) );
				}

				$values = isset( $settings['value'] ) ? (array) $settings['value'] : array();
				foreach ( $values as &$value ) {
					$value = is_array( $value ) ? ( isset( $value['value'] ) ? $value['value'] : '' ) : $value;
				}
				unset( $value );

				$problem = $this->purchase_row_problem( $values, $settings, self::form_words() );
				if ( '' !== $problem ) {
					return new \WP_Error( 'mint_segment_invalid_form', $problem, array( 'status' => 422 ) );
				}
			}

			if ( isset( self::PREDICTION_FILTERS[ $condition ] ) ) {
				if ( ! self::predictionFiltersAvailable() ) {
					return new \WP_Error( 'prediction_filters_not_available', __( 'This prediction condition needs WooCommerce and an up to date Mail Mint Pro.', 'mrm' ), array( 'status' => 422 ) );
				}

				$values = isset( $settings['value'] ) ? (array) $settings['value'] : array();
				foreach ( $values as &$value ) {
					$value = is_array( $value ) ? ( isset( $value['value'] ) ? $value['value'] : '' ) : $value;
				}
				unset( $value );

				$problem = 'wc_churn_risk' === $condition ? self::churn_risk_problem( $values, $settings ) : self::prediction_row_problem( $condition, $settings );
				if ( '' !== $problem ) {
					return new \WP_Error( 'mint_segment_invalid_prediction', $problem, array( 'status' => 422 ) );
				}
			}

			if ( 'engagement_tier_is' === $condition ) {
				if ( ! self::engagementFiltersAvailable() ) {
					return new \WP_Error( 'engagement_filters_not_available', __( 'The Engagement Tier condition needs an up to date Mail Mint Pro.', 'mrm' ), array( 'status' => 422 ) );
				}

				$values = isset( $settings['value'] ) ? (array) $settings['value'] : array();
				foreach ( $values as &$value ) {
					$value = is_array( $value ) ? ( isset( $value['value'] ) ? $value['value'] : '' ) : $value;
				}
				unset( $value );

				$problem = self::engagement_row_problem( $values, $settings );
				if ( '' !== $problem ) {
					return new \WP_Error( 'mint_segment_invalid_engagement_tier', $problem, array( 'status' => 422 ) );
				}
			}

			if ( isset( self::MEMBERSHIP_FILTERS[ $condition ] ) ) {
				if ( ! self::membershipFiltersAvailable() ) {
					return new \WP_Error( 'membership_filters_not_available', __( 'This membership condition needs WooCommerce and an up to date Mail Mint Pro.', 'mrm' ), array( 'status' => 422 ) );
				}

				$values = isset( $settings['value'] ) ? (array) $settings['value'] : array();
				foreach ( $values as &$value ) {
					$value = is_array( $value ) ? ( isset( $value['value'] ) ? $value['value'] : '' ) : $value;
				}
				unset( $value );

				$problem = $this->membership_row_problem( $condition, $values, $settings );
				if ( '' !== $problem ) {
					return new \WP_Error( 'mint_segment_invalid_membership', $problem, array( 'status' => 422 ) );
				}
			}

			if ( isset( self::CART_FILTERS[ $condition ] ) ) {
				if ( ! self::cartFiltersAvailable() ) {
					return new \WP_Error( 'cart_filters_not_available', __( 'This abandoned cart condition needs an up to date Mail Mint Pro.', 'mrm' ), array( 'status' => 422 ) );
				}

				$values = isset( $settings['value'] ) ? (array) $settings['value'] : array();
				foreach ( $values as &$value ) {
					$value = is_array( $value ) ? ( isset( $value['value'] ) ? $value['value'] : '' ) : $value;
				}
				unset( $value );

				$problem = $this->cart_row_problem( $condition, $values, $settings );
				if ( '' !== $problem ) {
					return new \WP_Error( 'mint_segment_invalid_cart', $problem, array( 'status' => 422 ) );
				}
			}

			if ( isset( self::PURCHASE_FILTERS[ $condition ] ) && ! self::purchaseFiltersAvailable() ) {
				return new \WP_Error( 'purchase_filters_not_available', __( 'This purchase condition needs an up to date Mail Mint Pro.', 'mrm' ), array( 'status' => 422 ) );
			}

			if ( 'wc_purchased_product' === $condition || isset( self::PURCHASE_FILTERS[ $condition ] ) ) {
				$settings = isset( $filter['action_values'] ) && is_array( $filter['action_values'] ) ? $filter['action_values'] : $filter;
				$values   = isset( $settings['value'] ) ? (array) $settings['value'] : array();
				foreach ( $values as &$value ) {
					$value = is_array( $value ) ? ( isset( $value['id'] ) ? $value['id'] : ( isset( $value['value'] ) ? $value['value'] : '' ) ) : $value;
				}
				unset( $value );

				$problem = $this->purchase_problem( $condition, $values, $settings );
				if ( '' !== $problem ) {
					return new \WP_Error( 'mint_segment_invalid_purchase', $problem, array( 'status' => 422 ) );
				}
			}
		}

		return true;
	}

	/**
	 * Parse and validate filter rule
	 *
	 * @param array $rule Filter rule.
	 * @return array|\WP_Error Parsed rule or error.
	 * @since 1.25.0
	 */
	public function parseFilterRule( array $rule ) {
		if ( ! isset( $rule['name'] ) || ! isset( $rule['condition'] ) || ! isset( $rule['value'] ) ) {
			return new \WP_Error(
				'invalid_filter_rule',
				__( 'Filter rule must contain name, condition, and value fields.', 'mrm' )
			);
		}

		return array(
			'name'      => sanitize_text_field( $rule['name'] ),
			'condition' => sanitize_text_field( $rule['condition'] ),
			'value'     => is_array( $rule['value'] ) ? array_map( 'sanitize_text_field', $rule['value'] ) : array( sanitize_text_field( $rule['value'] ) ),
		);
	}

	/**
	 * Format and normalize filter rule
	 *
	 * @param array $rule Filter rule.
	 * @return array Formatted rule.
	 * @since 1.25.0
	 */
	public function formatFilterRule( array $rule ) {
		$formatted = array(
			'name'      => isset( $rule['name'] ) ? sanitize_text_field( $rule['name'] ) : '',
			'condition' => isset( $rule['condition'] ) ? sanitize_text_field( $rule['condition'] ) : '',
			'value'     => isset( $rule['value'] ) ? $rule['value'] : array(),
		);

		if ( ! is_array( $formatted['value'] ) ) {
			$formatted['value'] = array( $formatted['value'] );
		}

		return $formatted;
	}

	/**
	 * Get contacts matching WHERE clause
	 *
	 * @param string $where_clause SQL WHERE clause.
	 * @param array  $params Query parameters (page, per_page, order_by, order_type).
	 * @return array Paginated contact results.
	 * @since 1.25.0
	 */
	public function getContacts( $where_clause, $params = array() ) {
		global $wpdb;
		$contacts_table = $wpdb->prefix . ContactSchema::$table_name;

		$page       = isset( $params['page'] ) ? absint( $params['page'] ) : 1;
		$per_page   = isset( $params['per_page'] ) ? absint( $params['per_page'] ) : 25;
		$order_by   = isset( $params['order_by'] ) ? sanitize_text_field( $params['order_by'] ) : 'email';
		$order_type = isset( $params['order_type'] ) ? sanitize_text_field( $params['order_type'] ) : 'ASC';
		$count_only = isset( $params['count_only'] ) ? (bool) $params['count_only'] : false;
		$offset     = ( $page - 1 ) * $per_page;

		if ( $count_only ) {
			$query = $wpdb->prepare( 'SELECT COUNT(id) FROM %i AS c1 WHERE ', $contacts_table );
			$query .= $where_clause;
			$count  = $wpdb->get_var( $query );

			return $this->query_error() ?: $count;
		}

		$allowed_order_by = array( 'id', 'email', 'first_name', 'last_name', 'status', 'created_at', 'updated_at' );
		$order_by         = in_array( $order_by, $allowed_order_by, true ) ? $order_by : 'email';
		$order_type       = strtoupper( $order_type ) === 'DESC' ? 'DESC' : 'ASC';

		$query  = $wpdb->prepare( 'SELECT * FROM %i AS c1 WHERE ', $contacts_table );
		$query .= $where_clause;
		$query .= $wpdb->prepare( " ORDER BY %i {$order_type}", $order_by );
		$query .= $wpdb->prepare( ' LIMIT %d, %d', $offset, $per_page );

		$count_query  = $wpdb->prepare( 'SELECT COUNT(id) FROM %i AS c1 WHERE ', $contacts_table );
		$count_query .= $where_clause;

		try {
			$data        = $wpdb->get_results( $query, ARRAY_A );
			$error       = $this->query_error();
			$total_count = $wpdb->get_var( $count_query );
			$error       = $error ?: $this->query_error();

			if ( $error ) {
				return $error;
			}

			if ( null === $data ) {
				return array(
					'data'        => array(),
					'total_count' => 0,
					'total_pages' => 0,
				);
			}

			return array(
				'data'        => $data,
				'total_count' => (int) $total_count,
				'total_pages' => $per_page > 0 ? ceil( $total_count / $per_page ) : 0,
			);
		} catch ( \Exception $e ) {
			return array(
				'data'        => array(),
				'total_count' => 0,
				'total_pages' => 0,
			);
		}
	}

	/**
	 * Count matching contacts grouped by subscription status.
	 *
	 * @param string $where_clause SQL WHERE clause.
	 * @return array Status counts keyed like the contacts list `count_status` payload.
	 * @since 1.25.0
	 */
	public function getStatusCounts( $where_clause ) {
		global $wpdb;
		$contacts_table = $wpdb->prefix . ContactSchema::$table_name;

		$query  = $wpdb->prepare( 'SELECT c1.status, COUNT(c1.id) AS total FROM %i AS c1 WHERE ', $contacts_table );
		$query .= $where_clause;
		$query .= ' GROUP BY c1.status';

		$rows  = $wpdb->get_results( $query, ARRAY_A );
		$error = $this->query_error();

		if ( $error ) {
			return $error;
		}

		$counts = array(
			'subscribed'    => 0,
			'unsubscribed'  => 0,
			'pending'       => 0,
			'bounced'       => 0,
			'complained'    => 0,
			'inactive'      => 0,
			'transactional' => 0,
		);

		foreach ( (array) $rows as $row ) {
			if ( isset( $counts[ $row['status'] ] ) ) {
				$counts[ $row['status'] ] = (int) $row['total'];
			}
		}

		$counts['total_status'] = array_sum( $counts );
		return $counts;
	}

	/**
	 * Retrieve the IDs of every contact matching the WHERE clause.
	 *
	 * @param string $where_clause SQL WHERE clause.
	 * @return array Contact IDs.
	 * @since 1.25.0
	 */
	public function getContactIds( $where_clause ) {
		global $wpdb;
		$contacts_table = $wpdb->prefix . ContactSchema::$table_name;

		$query  = $wpdb->prepare( 'SELECT c1.id FROM %i AS c1 WHERE ', $contacts_table );
		$query .= $where_clause;

		$ids = $wpdb->get_col( $query );

		return $this->query_error() ?: array_map( 'absint', (array) $ids );
	}

	/**
	 * Build one WHERE clause for several saved segments: a contact in any of them matches.
	 *
	 * @param array $segment_ids Segment ids.
	 * @return string SQL WHERE clause. Matches nobody when no id is a segment.
	 * @since 1.33.0
	 */
	public function whereForSegments( array $segment_ids ) {
		$clauses = array();

		foreach ( array_unique( array_filter( array_map( 'absint', $segment_ids ) ) ) as $segment_id ) {
			$clause    = $this->segmentClause( $segment_id, 0 );
			$clauses[] = '(' . ( null === $clause ? self::MATCH_NOBODY : $clause ) . ')';
		}

		return $clauses ? implode( ' OR ', $clauses ) : self::MATCH_NOBODY;
	}

	/**
	 * Whether a saved segment's rules can run: it exists, has rules, its grouping fits them,
	 * and every Segment row in it (and in the segments those use) can run too.
	 *
	 * @param int $segment_id Segment id.
	 * @return bool
	 * @since 1.33.0
	 */
	public function segmentCanRun( $segment_id ) {
		return null !== $this->segmentClause( absint( $segment_id ), 0 );
	}

	/**
	 * The saved rules of a segment, or null when the id is not a saved segment.
	 *
	 * @param int $segment_id Segment id.
	 * @return array|null `filters` and `logic` (null for an older segment).
	 * @since 1.33.0
	 */
	private function segmentDefinition( $segment_id ) {
		$segment = $segment_id > 0 ? ContactGroupModel::get( $segment_id ) : null;

		if ( ! is_array( $segment ) || 'segments' !== $segment['type'] || ! is_serialized( $segment['data'] ) ) {
			return null;
		}

		// Arrays only: stored filters must never build an object.
		$data = unserialize( $segment['data'], array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize

		return array(
			'filters' => is_array( $data ) && isset( $data['filters'] ) && is_array( $data['filters'] ) ? $data['filters'] : array(),
			'logic'   => is_array( $data ) && isset( $data['logic'] ) ? $data['logic'] : null,
		);
	}

	/**
	 * The WHERE clause of one saved segment, or null when it cannot run.
	 *
	 * It cannot run when the id is not a saved segment, it has no rules, its grouping does not fit,
	 * it sits deeper than MAX_SEGMENT_DEPTH, it is already in the chain being built (a loop),
	 * or one of its own Segment rows cannot run.
	 *
	 * @param int $segment_id Segment id.
	 * @param int $depth How many Segment rows deep it is used, 0 for the segment itself.
	 * @return string|null
	 * @since 1.33.0
	 */
	private function segmentClause( $segment_id, $depth ) {
		if ( $depth > self::MAX_SEGMENT_DEPTH || in_array( $segment_id, $this->segment_chain, true ) ) {
			return null;
		}

		$definition = $this->segmentDefinition( $segment_id );
		if ( null === $definition || empty( $definition['filters'] ) || ( null !== $definition['logic'] && '' !== $this->logicProblem( $definition['filters'], $definition['logic'] ) ) ) {
			return null;
		}

		$outer = array( $this->segment_chain, $this->segment_depth, $this->segment_row_failed );

		$this->segment_chain[]    = $segment_id;
		$this->segment_depth      = $depth;
		$this->segment_row_failed = false;

		$where  = $this->whereForDefinition( $definition['filters'], $definition['logic'] );
		$failed = $this->segment_row_failed;

		list( $this->segment_chain, $this->segment_depth, $this->segment_row_failed ) = $outer;

		return $failed || self::MATCH_NOBODY === $where ? null : $where;
	}

	/**
	 * The SQL of a Segment row: the contact matches the rules of any (or none) of the picked segments.
	 *
	 * When any picked segment cannot run, the row cannot run: it gives null and marks the definition
	 * it sits in, which then matches nobody. "None of" must never widen to everybody.
	 *
	 * @param string $condition `pick_any_of` or `pick_none_of`.
	 * @param array  $values Picked segment ids.
	 * @return string|null
	 * @since 1.33.0
	 */
	private function segment_row( $condition, array $values ) {
		$ids   = array_values( array_unique( array_filter( array_map( 'absint', $values ) ) ) );
		$parts = array();

		if ( in_array( $condition, self::$kind_operators['segment'], true ) && $ids && count( $ids ) <= self::MAX_SEGMENT_PICKS ) {
			foreach ( $ids as $id ) {
				$clause = $this->segmentClause( $id, $this->segment_depth + 1 );
				if ( null === $clause ) {
					$parts = array();
					break;
				}
				$parts[] = '(' . $clause . ')';
			}
		}

		if ( ! $parts ) {
			$this->segment_row_failed = true;

			return null;
		}

		$any = implode( ' OR ', $parts );

		return 'pick_none_of' === $condition ? '( ( ' . $any . ' ) IS NOT TRUE )' : '(' . $any . ')';
	}

	/**
	 * Build a definition so that a Segment row that cannot run makes the whole definition match nobody.
	 *
	 * Older shapes skip a row they cannot run, which would widen the audience, so this is checked here.
	 *
	 * @param callable $build Builds the WHERE clause.
	 * @return string SQL WHERE clause.
	 * @since 1.33.0
	 */
	private function withSegmentGuard( callable $build ) {
		$outer = $this->segment_row_failed;

		$this->segment_row_failed = false;

		$where  = $build();
		$failed = $this->segment_row_failed;

		$this->segment_row_failed = $outer || $failed;

		return $failed ? self::MATCH_NOBODY : $where;
	}

	/**
	 * Count the contacts matching the WHERE clause.
	 *
	 * @param string $where_clause SQL WHERE clause.
	 * @return int|\WP_Error
	 * @since 1.33.0
	 */
	public function count( $where_clause ) {
		global $wpdb;

		$query = $wpdb->prepare( 'SELECT COUNT(c1.id) FROM %i AS c1 WHERE ', $wpdb->prefix . ContactSchema::$table_name ) . $where_clause;
		$count = $wpdb->get_var( $query ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		return $this->query_error() ?: (int) $count;
	}

	/**
	 * Get the next page of matching contacts after a contact id, ordered by id.
	 *
	 * Paging by id, not by position, means a contact that joins or leaves the audience
	 * between two pages never makes another contact get skipped or repeated.
	 *
	 * @param string $where_clause SQL WHERE clause.
	 * @param int    $after_id Last contact id of the previous page, 0 for the first page.
	 * @param int    $limit Page size.
	 * @param array  $columns Contact column names to return.
	 * @return array|\WP_Error Rows as associative arrays.
	 * @since 1.33.0
	 */
	public function batchAfter( $where_clause, $after_id, $limit, array $columns = array( 'id', 'email' ) ) {
		global $wpdb;

		$select = array();
		foreach ( $columns as $column ) {
			$select[] = $wpdb->prepare( 'c1.%i', $column );
		}

		$query  = 'SELECT ' . implode( ', ', $select );
		$query .= $wpdb->prepare( ' FROM %i AS c1 WHERE ', $wpdb->prefix . ContactSchema::$table_name );
		$query .= '( ' . $where_clause . ' )';
		$query .= $wpdb->prepare( ' AND c1.id > %d ORDER BY c1.id ASC LIMIT %d', $after_id, $limit );
		$rows   = $wpdb->get_results( $query, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		return $this->query_error() ?: (array) $rows;
	}

	/**
	 * Check whether one contact matches the WHERE clause, without loading the audience.
	 *
	 * @param string $where_clause SQL WHERE clause.
	 * @param int    $contact_id Contact id.
	 * @return bool|\WP_Error
	 * @since 1.33.0
	 */
	public function contactMatches( $where_clause, $contact_id ) {
		global $wpdb;

		$query  = $wpdb->prepare( 'SELECT c1.id FROM %i AS c1 WHERE ', $wpdb->prefix . ContactSchema::$table_name );
		$query .= '( ' . $where_clause . ' )';
		$query .= $wpdb->prepare( ' AND c1.id = %d LIMIT 1', $contact_id );
		$found  = $wpdb->get_var( $query ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		return $this->query_error() ?: null !== $found;
	}

	/**
	 * The error from the query that just ran, if it failed.
	 *
	 * A failed query must never be read as "nobody matched".
	 *
	 * @return \WP_Error|null
	 * @since 1.33.0
	 */
	private function query_error() {
		global $wpdb;

		if ( '' === (string) $wpdb->last_error ) {
			return null;
		}

		return new \WP_Error( 'mint_segment_query_failed', __( 'The segment could not be read because the database query failed.', 'mrm' ), array( 'status' => 500, 'db_error' => $wpdb->last_error ) );
	}

	// ========================================
	// Filter Operator Methods
	// ========================================

	private function are_exactly_in( $filter_name, $filter_value ) {
		global $wpdb;
		$filter_value = implode( ', ', $filter_value );

		if ( in_array( $filter_name, self::$contact_primary_field, true ) ) {
			return $wpdb->prepare( 'c1.%i IN (%s) ', $filter_name, $filter_value );
		}

		return $this->get_meta_join_query( $filter_name, $filter_value, 'IN' );
	}

	private function are_not_in( $filter_name, $filter_value ) {
		global $wpdb;
		$filter_value = implode( ', ', $filter_value );

		if ( in_array( $filter_name, self::$contact_primary_field, true ) ) {
			return $wpdb->prepare( 'c1.%i NOT IN (%s) ', $filter_name, $filter_value );
		}

		return $this->get_meta_join_query( $filter_name, $filter_value, 'NOT IN' );
	}

	private function contains( $filter_name, $filter_value ) {
		global $wpdb;
		$parts = array();

		foreach ( $filter_value as $value ) {
			$like    = '%' . $wpdb->esc_like( $value ) . '%';
			$parts[] = in_array( $filter_name, self::$contact_primary_field, true )
				? trim( $wpdb->prepare( 'c1.%i LIKE %s', $filter_name, $like ) )
				: trim( $this->get_meta_join_query( $filter_name, $like, 'LIKE' ) );
		}

		return implode( ' OR ', $parts );
	}

	private function does_not_contain( $filter_name, $filter_value ) {
		global $wpdb;
		$parts = array();

		foreach ( $filter_value as $value ) {
			$like    = '%' . $wpdb->esc_like( $value ) . '%';
			$parts[] = in_array( $filter_name, self::$contact_primary_field, true )
				? trim( $wpdb->prepare( 'c1.%i NOT LIKE %s', $filter_name, $like ) )
				: trim( $this->get_meta_join_query( $filter_name, $like, 'NOT LIKE' ) );
		}

		return implode( ' OR ', $parts );
	}

	private function starts_with( $filter_name, $filter_value ) {
		global $wpdb;
		$filter_value = implode( ', ', $filter_value );

		if ( in_array( $filter_name, self::$contact_primary_field, true ) ) {
			return $wpdb->prepare( "c1.%i LIKE %s ", $filter_name, $wpdb->esc_like( $filter_value ) . '%' );
		}

		return $this->get_meta_join_query( $filter_name, $wpdb->esc_like( $filter_value ) . '%', 'LIKE' );
	}

	private function does_not_start_with( $filter_name, $filter_value ) {
		global $wpdb;
		$filter_value = implode( ', ', $filter_value );

		if ( in_array( $filter_name, self::$contact_primary_field, true ) ) {
			return $wpdb->prepare( "c1.%i NOT LIKE %s ", $filter_name, $wpdb->esc_like( $filter_value ) . '%' );
		}

		return $this->get_meta_join_query( $filter_name, $wpdb->esc_like( $filter_value ) . '%', 'NOT LIKE' );
	}

	private function ends_with( $filter_name, $filter_value ) {
		global $wpdb;
		$filter_value = implode( ', ', $filter_value );

		if ( in_array( $filter_name, self::$contact_primary_field, true ) ) {
			return $wpdb->prepare( "c1.%i LIKE %s ", $filter_name, '%' . $wpdb->esc_like( $filter_value ) );
		}

		return $this->get_meta_join_query( $filter_name, '%' . $wpdb->esc_like( $filter_value ), 'LIKE' );
	}

	private function does_not_end_with( $filter_name, $filter_value ) {
		global $wpdb;
		$filter_value = implode( ', ', $filter_value );

		if ( in_array( $filter_name, self::$contact_primary_field, true ) ) {
			return $wpdb->prepare( "c1.%i NOT LIKE %s ", $filter_name, '%' . $wpdb->esc_like( $filter_value ) );
		}

		return $this->get_meta_join_query( $filter_name, '%' . $wpdb->esc_like( $filter_value ), 'NOT LIKE' );
	}

	private function have_been_entered( $filter_name ) {
		global $wpdb;

		if ( in_array( $filter_name, self::$contact_primary_field, true ) ) {
			return $wpdb->prepare( "c1.%i <> '' ", $filter_name );
		}

		return $this->get_meta_join_query( $filter_name, '', '<>' );
	}

	private function have_not_been_entered( $filter_name ) {
		global $wpdb;

		if ( in_array( $filter_name, self::$contact_primary_field, true ) ) {
			return $wpdb->prepare( "c1.%i = '' ", $filter_name );
		}

		return $this->get_meta_join_query( $filter_name, '', '=' );
	}

	/**
	 * The field holds nothing: no value at all, or an empty one.
	 *
	 * @param string $filter_name Field name.
	 * @return string SQL.
	 * @since 1.33.0
	 */
	private function is_empty( $filter_name ) {
		global $wpdb;

		if ( 'last_site_visit' === $filter_name || 'lms_last_activity' === $filter_name ) {
			return '';
		}

		// An order date is empty for a contact with no order at all.
		$order_date = $this->order_date_column( $filter_name );
		if ( $order_date ) {
			return "c1.email NOT IN (SELECT t2.email_address FROM {$order_date[0]} AS t2 WHERE t2.{$order_date[1]} IS NOT NULL AND t2.email_address IS NOT NULL)";
		}

		if ( in_array( $filter_name, self::$contact_primary_field, true ) ) {
			return $wpdb->prepare( "( c1.%i IS NULL OR c1.%i = '' )", $filter_name, $filter_name );
		}

		// A contact with no row for this field is empty too, so this is "not one of those who have a value".
		return 'NOT ( ' . trim( $this->get_meta_join_query( $filter_name, '', '<>' ) ) . ' )';
	}

	/**
	 * The field holds a value.
	 *
	 * @param string $filter_name Field name.
	 * @return string SQL.
	 * @since 1.33.0
	 */
	private function is_not_empty( $filter_name ) {
		global $wpdb;

		$order_date = $this->order_date_column( $filter_name );
		if ( $order_date ) {
			return "c1.email IN (SELECT t2.email_address FROM {$order_date[0]} AS t2 WHERE t2.{$order_date[1]} IS NOT NULL)";
		}

		if ( in_array( $filter_name, self::$contact_primary_field, true ) ) {
			return $wpdb->prepare( "( c1.%i IS NOT NULL AND c1.%i <> '' )", $filter_name, $filter_name );
		}

		return trim( $this->get_meta_join_query( $filter_name, '', '<>' ) );
	}

	/**
	 * The contact has at least one of the picked values: a list, a tag, a purchased category, tag or coupon,
	 * or a choice of a custom select field.
	 *
	 * @param string $filter_name Field name.
	 * @param array  $filter_value The picked values.
	 * @return string SQL, or empty when nothing usable is picked.
	 * @since 1.33.0
	 */
	private function pick_any_of( $filter_name, $filter_value ) {
		if ( empty( $filter_value ) ) {
			return '';
		}

		return in_array( $filter_name, self::$wc_select_fields, true )
			? trim( (string) $this->wc_select_field_includes_in( $filter_name, $filter_value ) )
			: trim( (string) $this->groups_includes_in( $filter_name, $filter_value ) );
	}

	/**
	 * The contact has every one of the picked values.
	 *
	 * @param string $filter_name Field name.
	 * @param array  $filter_value The picked values.
	 * @return string SQL, or empty when a picked value cannot be used.
	 * @since 1.33.0
	 */
	private function pick_all_of( $filter_name, $filter_value ) {
		$parts = array();
		foreach ( (array) $filter_value as $value ) {
			$part = $this->pick_any_of( $filter_name, array( $value ) );
			if ( '' === $part ) {
				return '';
			}
			$parts[] = '( ' . $part . ' )';
		}

		return implode( ' AND ', $parts );
	}

	/**
	 * The contact has none of the picked values. A contact who never bought anything has none of them too.
	 *
	 * @param string $filter_name Field name.
	 * @param array  $filter_value The picked values.
	 * @return string SQL, or empty when nothing usable is picked.
	 * @since 1.33.0
	 */
	private function pick_none_of( $filter_name, $filter_value ) {
		$any = $this->pick_any_of( $filter_name, $filter_value );

		// IS NOT TRUE keeps a contact the inner test cannot say anything about, where a plain NOT would drop it.
		return '' === $any ? '' : '( ( ' . $any . ' ) IS NOT TRUE )';
	}

	/**
	 * Where an order date field is stored.
	 *
	 * @param string $filter_name Field name.
	 * @return string[]|null Table name and column name, or null when the field is not an order date.
	 * @since 1.33.0
	 */
	private function order_date_column( $filter_name ) {
		global $wpdb;

		$columns = array(
			'first_order_date'     => array( $wpdb->prefix . 'mint_wc_customers', 'f_order_date' ),
			'last_order_date'      => array( $wpdb->prefix . 'mint_wc_customers', 'l_order_date' ),
			'edd_first_order_date' => array( $wpdb->prefix . 'mint_edd_customers', 'f_order_date' ),
			'edd_last_order_date'  => array( $wpdb->prefix . 'mint_edd_customers', 'l_order_date' ),
		);

		return isset( $columns[ $filter_name ] ) ? $columns[ $filter_name ] : null;
	}

	/**
	 * The day that was a number of days ago, in site time.
	 *
	 * Order dates and custom date fields are stored in site time, so the day is worked out
	 * here in site time and bound as a value, not left to the database clock.
	 *
	 * @param array $filter_value The number of days, as the row holds it.
	 * @return string `Y-m-d`, or empty when the number is not a whole number from 1 to 3650.
	 * @since 1.33.0
	 */
	private function day_days_ago( $filter_value ) {
		$days = isset( $filter_value[0] ) ? $filter_value[0] : '';

		if ( ! is_scalar( $days ) || ! ctype_digit( (string) $days ) || (int) $days < 1 || (int) $days > 3650 ) {
			return '';
		}

		return wp_date( 'Y-m-d', time() - (int) $days * DAY_IN_SECONDS );
	}

	/**
	 * The date falls in the last N days, up to and including today.
	 *
	 * @param string $filter_name Field name.
	 * @param array  $filter_value The number of days.
	 * @return string SQL, or empty when the number is not valid.
	 * @since 1.33.0
	 */
	private function in_the_last_days( $filter_name, $filter_value ) {
		$from = $this->day_days_ago( $filter_value );
		if ( '' === $from ) {
			return '';
		}

		if ( 'lms_last_activity' === $filter_name ) {
			return $this->lms_last_activity( 'between', $from, wp_date( 'Y-m-d' ) );
		}

		$today = wp_date( 'Y-m-d' );
		if ( $this->order_date_column( $filter_name ) ) {
			return trim( $this->{$filter_name . '_between'}( $from, $today ) );
		}

		return '( ' . trim( $this->get_meta_join_query( $filter_name, $from, '>=' ) ) . ' ) AND ( ' . trim( $this->get_meta_join_query( $filter_name, $today, '<=' ) ) . ' )';
	}

	/**
	 * The date is not in the last N days: older, in the future, or not set at all.
	 *
	 * Unlike "more than N days ago", a contact with no date matches. IS NOT TRUE keeps them, as "none of" does.
	 *
	 * @param string $filter_name Field name.
	 * @param array  $filter_value The number of days.
	 * @return string SQL, or empty when the number is not valid.
	 * @since 1.33.0
	 */
	private function not_in_the_last_days( $filter_name, $filter_value ) {
		// Never seen is unknown, not "long ago" (spec 0008, AC-17). The same goes for no learning activity (spec 0010, AC-10).
		if ( 'last_site_visit' === $filter_name || 'lms_last_activity' === $filter_name ) {
			return '';
		}

		$in_the_last = $this->in_the_last_days( $filter_name, $filter_value );

		return '' === $in_the_last ? '' : '( ( ' . $in_the_last . ' ) IS NOT TRUE )';
	}

	/**
	 * The date is more than N days ago.
	 *
	 * @param string $filter_name Field name.
	 * @param array  $filter_value The number of days.
	 * @return string SQL, or empty when the number is not valid.
	 * @since 1.33.0
	 */
	private function more_than_days_ago( $filter_name, $filter_value ) {
		$before = $this->day_days_ago( $filter_value );
		if ( '' === $before ) {
			return '';
		}

		if ( 'lms_last_activity' === $filter_name ) {
			return $this->lms_last_activity( 'before', $before );
		}

		if ( $this->order_date_column( $filter_name ) ) {
			return trim( $this->$filter_name( $before, '<' ) );
		}

		// An empty stored value sorts before every date, so it is ruled out by name.
		return '( ' . trim( $this->get_meta_join_query( $filter_name, $before, '<' ) ) . ' ) AND ( ' . trim( $this->get_meta_join_query( $filter_name, '', '<>' ) ) . ' )';
	}

	/**
	 * Compare a number field with one value. The order totals have their own columns; other fields are contact meta.
	 *
	 * @param string $filter_name Field name.
	 * @param mixed  $value The number to compare with.
	 * @param string $operator One of the SQL comparison signs.
	 * @return string SQL, or empty when the value is not a number.
	 * @since 1.33.0
	 */
	private function number_compare( $filter_name, $value, $operator ) {
		if ( ! is_numeric( $value ) ) {
			return '';
		}

		$wc_fields = array( 'total_order_count', 'total_order_value', 'average_order_value', 'edd_total_order_count', 'edd_total_order_value', 'edd_average_order_value' );

		return in_array( $filter_name, $wc_fields, true )
			? trim( $this->$filter_name( $value, $operator ) )
			: trim( $this->get_meta_join_query( $filter_name, $value, $operator, true ) );
	}

	private function at_least( $filter_name, $filter_value ) {
		return $this->number_compare( $filter_name, isset( $filter_value[0] ) ? $filter_value[0] : '', '>=' );
	}

	private function at_most( $filter_name, $filter_value ) {
		return $this->number_compare( $filter_name, isset( $filter_value[0] ) ? $filter_value[0] : '', '<=' );
	}

	/**
	 * A number from one value to another, both ends included.
	 *
	 * @param string $filter_name Field name.
	 * @param array  $filter_value The lower number.
	 * @param array  $full_filter The whole row; the higher number is `value_end`.
	 * @return string SQL, or empty when a number is missing or the range is upside down.
	 * @since 1.33.0
	 */
	private function between_numbers( $filter_name, $filter_value, $full_filter = array() ) {
		$low  = isset( $filter_value[0] ) ? $filter_value[0] : '';
		$high = isset( $full_filter['value_end'] ) ? $full_filter['value_end'] : '';

		if ( ! is_numeric( $low ) || ! is_numeric( $high ) || (float) $low > (float) $high ) {
			return '';
		}

		return '( ' . $this->number_compare( $filter_name, $low, '>=' ) . ' ) AND ( ' . $this->number_compare( $filter_name, $high, '<=' ) . ' )';
	}

	private function email_subscription_status_is_equal( $filter_name, $filter_value ) {
		global $wpdb;
		$filter_value = isset( $filter_value[0] ) ? $filter_value[0] : '';

		return $wpdb->prepare( "c1.%i = %s ", $filter_name, $filter_value );
	}

	private function email_subscription_status_is_not_equal( $filter_name, $filter_value ) {
		global $wpdb;
		$filter_value = isset( $filter_value[0] ) ? $filter_value[0] : '';

		return $wpdb->prepare( "c1.%i <> %s ", $filter_name, $filter_value );
	}

	private function greater_than( $filter_name, $filter_value ) {
		$filter_value = isset( $filter_value[0] ) ? $filter_value[0] : '';
		$wc_fields    = array( 'total_order_count', 'total_order_value', 'average_order_value', 'edd_total_order_count', 'edd_total_order_value', 'edd_average_order_value' );

		if ( in_array( $filter_name, $wc_fields, true ) ) {
			return $this->$filter_name( $filter_value, '>' );
		}

		return $this->get_meta_join_query( $filter_name, $filter_value, '>', true );
	}

	private function less_than( $filter_name, $filter_value ) {
		$filter_value = isset( $filter_value[0] ) ? $filter_value[0] : '';
		$wc_fields    = array( 'total_order_count', 'total_order_value', 'average_order_value', 'edd_total_order_count', 'edd_total_order_value', 'edd_average_order_value' );

		if ( in_array( $filter_name, $wc_fields, true ) ) {
			return $this->$filter_name( $filter_value, '<' );
		}

		return $this->get_meta_join_query( $filter_name, $filter_value, '<', true );
	}

	private function equal( $filter_name, $filter_value ) {
		$filter_value = isset( $filter_value[0] ) ? $filter_value[0] : '';
		$wc_fields    = array( 'total_order_count', 'total_order_value', 'average_order_value', 'edd_total_order_count', 'edd_total_order_value', 'edd_average_order_value' );

		if ( in_array( $filter_name, $wc_fields, true ) ) {
			return $this->$filter_name( $filter_value, '=' );
		}

		return $this->get_meta_join_query( $filter_name, $filter_value, '=', true );
	}

	private function does_not_equal( $filter_name, $filter_value ) {
		$filter_value = isset( $filter_value[0] ) ? $filter_value[0] : '';
		$wc_fields    = array( 'total_order_count', 'total_order_value', 'average_order_value', 'edd_total_order_count', 'edd_total_order_value', 'edd_average_order_value' );

		if ( in_array( $filter_name, $wc_fields, true ) ) {
			return $this->$filter_name( $filter_value, '<>' );
		}

		return $this->get_meta_join_query( $filter_name, $filter_value, '<>', true );
	}

	private function before( $filter_name, $filter_value ) {
		global $wpdb;
		$filter_value = isset( $filter_value[0] ) ? $filter_value[0] : '';

		if ( 'lms_last_activity' === $filter_name ) {
			return $this->lms_last_activity( 'before', $filter_value );
		}

		if ( 'first_order_date' === $filter_name || 'last_order_date' === $filter_name || 'edd_first_order_date' === $filter_name || 'edd_last_order_date' === $filter_name ) {
			return $this->$filter_name( $filter_value, '<' );
		}

		return $this->get_meta_join_query( $filter_name, $filter_value, '<' );
	}

	private function after( $filter_name, $filter_value ) {
		global $wpdb;
		$filter_value = isset( $filter_value[0] ) ? $filter_value[0] : '';

		if ( 'lms_last_activity' === $filter_name ) {
			return $this->lms_last_activity( 'after', $filter_value );
		}

		if ( 'first_order_date' === $filter_name || 'last_order_date' === $filter_name || 'edd_first_order_date' === $filter_name || 'edd_last_order_date' === $filter_name ) {
			return $this->$filter_name( $filter_value, '>' );
		}

		return $this->get_meta_join_query( $filter_name, $filter_value, '>' );
	}

	private function in_the_date( $filter_name, $filter_value ) {
		global $wpdb;
		$filter_value = isset( $filter_value[0] ) ? $filter_value[0] : '';

		if ( 'lms_last_activity' === $filter_name ) {
			return $this->lms_last_activity( 'on', $filter_value );
		}

		if ( 'first_order_date' === $filter_name || 'last_order_date' === $filter_name || 'edd_first_order_date' === $filter_name || 'edd_last_order_date' === $filter_name ) {
			return $this->$filter_name( $filter_value, '=' );
		}

		return $this->get_meta_join_query( $filter_name, $filter_value, '=' );
	}

	private function in_the_between_dates( $filter_name, $start_date, $filter = array() ) {
		$start_date = isset( $start_date[0] ) ? $start_date[0] : '';
		$end_date   = isset( $filter['endDate'] ) ? $filter['endDate'] : '';

		if ( 'lms_last_activity' === $filter_name ) {
			return $this->lms_last_activity( 'between', $start_date, $end_date );
		}

		if ( 'first_order_date' === $filter_name || 'last_order_date' === $filter_name || 'edd_first_order_date' === $filter_name || 'edd_last_order_date' === $filter_name ) {
			return $this->{$filter_name . '_between'}( $start_date, $end_date );
		}

		if ( 'last_site_visit' === $filter_name && '' !== $start_date && '' !== $end_date ) {
			return '( ' . trim( $this->get_meta_join_query( $filter_name, $start_date, '>=' ) ) . ' ) AND ( ' . trim( $this->get_meta_join_query( $filter_name, $end_date, '<=' ) ) . ' )';
		}

		return '';
	}

	private function groups_includes_in( $filter_name, $filter_value ) {
		global $wpdb;
		$contact_table       = $wpdb->prefix . ContactSchema::$table_name;
		$contact_group_pivot = $wpdb->prefix . ContactGroupPivotSchema::$table_name;
		$filter_value        = implode( ', ', array_map( 'absint', $filter_value ) );

		if ( in_array( $filter_name, self::$contact_primary_field, true ) ) {
			$query  = $wpdb->prepare( 'c1.id IN (SELECT c2.id FROM %i AS c2 ', $contact_table );
			$query .= $wpdb->prepare( 'JOIN %i AS cgp1 ', $contact_group_pivot );
			$query .= 'ON c2.id = cgp1.contact_id ';
			$query .= $wpdb->prepare( 'WHERE cgp1.group_id IN (%1s)) ', $filter_value );

			return $query;
		}

		return $this->get_meta_join_query( $filter_name, $filter_value, 'IN' );
	}

	private function groups_does_not_include_in( $filter_name, $filter_value ) {
		global $wpdb;
		$contact_table       = $wpdb->prefix . ContactSchema::$table_name;
		$contact_group_pivot = $wpdb->prefix . ContactGroupPivotSchema::$table_name;
		$filter_value        = implode( ', ', array_map( 'absint', $filter_value ) );

		if ( in_array( $filter_name, self::$contact_primary_field, true ) ) {
			$query  = $wpdb->prepare( 'c1.id NOT IN (SELECT c3.id FROM %i AS c3 ', $contact_table );
			$query .= $wpdb->prepare( 'JOIN %i AS cgp2 ', $contact_group_pivot );
			$query .= 'ON c3.id = cgp2.contact_id ';
			$query .= $wpdb->prepare( 'WHERE cgp2.group_id IN (%1s)) ', $filter_value );

			return $query;
		}

		return $this->get_meta_join_query( $filter_name, $filter_value, 'NOT IN' );
	}

	private function custom_field_includes_in( $filter_name, $filter_value ) {
		return $this->custom_field_match( $filter_name, $filter_value, '=', 'LIKE' );
	}

	private function custom_field_does_not_include_in( $filter_name, $filter_value ) {
		return $this->custom_field_match( $filter_name, $filter_value, '<>', 'NOT LIKE' );
	}

	/**
	 * Match a custom field on its exact stored value, or on one ticked option for a checkbox field.
	 *
	 * Checkbox values are stored with maybe_serialize(), so the option is matched as its
	 * serialized token (s:2:"Go";). A bare substring would also match "Gopher".
	 *
	 * @param string $filter_name Custom field slug.
	 * @param array  $filter_value Filter values.
	 * @param string $operator Operator for a single value field.
	 * @param string $checkbox_operator Operator for a checkbox field.
	 * @return string
	 * @since 1.33.0
	 */
	private function custom_field_match( $filter_name, $filter_value, $operator, $checkbox_operator ) {
		global $wpdb;
		$filter_value = isset( $filter_value[0] ) ? $filter_value[0] : '';

		if ( null === self::$checkbox_field_slugs ) {
			$fields                     = CustomFieldModel::get_custom_fields_by_type( 'checkboxField' );
			self::$checkbox_field_slugs = is_array( $fields ) ? wp_list_pluck( $fields, 'slug' ) : array();
		}

		if ( in_array( $filter_name, self::$checkbox_field_slugs, true ) ) {
			$token = 's:' . strlen( $filter_value ) . ':"' . $filter_value . '";';

			return $this->get_meta_join_query( $filter_name, '%' . $wpdb->esc_like( $token ) . '%', $checkbox_operator );
		}

		return $this->get_meta_join_query( $filter_name, $filter_value, $operator );
	}

	// ========================================
	// WooCommerce Filter Methods
	// ========================================

	private function total_order_count( $filter_value, $operator ) {
		global $wpdb;
		$wc_customers_table = $wpdb->prefix . 'mint_wc_customers';

		return $wpdb->prepare( "c1.email IN (SELECT t2.email_address FROM {$wc_customers_table} AS t2 WHERE t2.total_order_count {$operator} %d) ", $filter_value );
	}

	private function total_order_value( $filter_value, $operator ) {
		global $wpdb;
		$wc_customers_table = $wpdb->prefix . 'mint_wc_customers';

		return $wpdb->prepare( "c1.email IN (SELECT t2.email_address FROM {$wc_customers_table} AS t2 WHERE t2.total_order_value {$operator} %s) ", $filter_value );
	}

	private function average_order_value( $filter_value, $operator ) {
		global $wpdb;
		$wc_customers_table = $wpdb->prefix . 'mint_wc_customers';
		$decimal_precision  = get_option( 'woocommerce_price_num_decimals', 2 );

		return $wpdb->prepare( "c1.email IN (SELECT t2.email_address FROM {$wc_customers_table} AS t2 WHERE ROUND(t2.aov, %d) {$operator} %s) ", $decimal_precision, round( $filter_value, $decimal_precision ) );
	}

	private function is_exist( $filter_name, $filter_value ) {
		global $wpdb;
		$customers_table = ( 0 === strpos( (string) $filter_name, 'edd_' ) )
			? $wpdb->prefix . 'mint_edd_customers'
			: $wpdb->prefix . 'mint_wc_customers';

		return "c1.email IN (SELECT DISTINCT t2.email_address FROM {$customers_table} AS t2) ";
	}

	private function is_not_exist( $filter_name, $filter_value ) {
		global $wpdb;
		$customers_table = ( 0 === strpos( (string) $filter_name, 'edd_' ) )
			? $wpdb->prefix . 'mint_edd_customers'
			: $wpdb->prefix . 'mint_wc_customers';

		// One row with no email would make NOT IN match nobody.
		return "c1.email NOT IN (SELECT DISTINCT t2.email_address FROM {$customers_table} AS t2 WHERE t2.email_address IS NOT NULL) ";
	}

	private function first_order_date( $filter_value, $operator ) {
		global $wpdb;
		$wc_customers_table = $wpdb->prefix . 'mint_wc_customers';

		return $wpdb->prepare( "c1.email IN (SELECT t2.email_address FROM {$wc_customers_table} AS t2 WHERE DATE(t2.f_order_date) {$operator} %s) ", $filter_value );
	}

	private function last_order_date( $filter_value, $operator ) {
		global $wpdb;
		$wc_customers_table = $wpdb->prefix . 'mint_wc_customers';

		return $wpdb->prepare( "c1.email IN (SELECT t2.email_address FROM {$wc_customers_table} AS t2 WHERE DATE(t2.l_order_date) {$operator} %s) ", $filter_value );
	}

	private function first_order_date_between( $start_date, $end_date ) {
		global $wpdb;
		$wc_customers_table = $wpdb->prefix . 'mint_wc_customers';

		return $wpdb->prepare( "c1.email IN (SELECT t2.email_address FROM {$wc_customers_table} AS t2 WHERE DATE(t2.f_order_date) BETWEEN %s AND %s) ", $start_date, $end_date );
	}

	private function last_order_date_between( $start_date, $end_date ) {
		global $wpdb;
		$wc_customers_table = $wpdb->prefix . 'mint_wc_customers';

		return $wpdb->prepare( "c1.email IN (SELECT t2.email_address FROM {$wc_customers_table} AS t2 WHERE DATE(t2.l_order_date) BETWEEN %s AND %s) ", $start_date, $end_date );
	}

	private function wc_select_field_includes_in( $filter_name, $filter_value ) {
		if ( empty( $filter_value ) || ! in_array( $filter_name, self::$wc_select_fields, true ) ) {
			return '';
		}

		return $this->$filter_name( $filter_value, 'JSON_CONTAINS' );
	}

	private function wc_select_field_does_not_include_in( $filter_name, $filter_value ) {
		if ( empty( $filter_value ) || ! in_array( $filter_name, self::$wc_select_fields, true ) ) {
			return '';
		}

		return $this->$filter_name( $filter_value, 'NOT JSON_CONTAINS' );
	}

	private function purchased_products( $values, $operator ) {
		global $wpdb;
		$wc_customers_table = $wpdb->prefix . 'mint_wc_customers';

		$json_clauses = array();
		foreach ( $values as $value ) {
			$json_clauses[] = $wpdb->prepare( "{$operator}(t2.purchased_products, %s)", wp_json_encode( absint( $value ) ) ); // Rollup stores ids as JSON numbers; values arrive as strings.
		}

		$where_clause = implode( ' OR ', $json_clauses );

		return "c1.email IN (SELECT t2.email_address FROM {$wc_customers_table} AS t2 WHERE ({$where_clause})) ";
	}

	/**
	 * Contacts who bought the chosen products inside a time range, read from the order index.
	 *
	 * @param string $filter_name Field name. Only `purchased_products` is served.
	 * @param array  $filter_value Product or variation ids.
	 * @param array  $full_filter The whole row: `operator` and the timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_purchased_product( $filter_name, $filter_value, $full_filter = array() ) {
		global $wpdb;

		$ids      = array_values( array_unique( array_map( 'absint', (array) $filter_value ) ) );
		$operator = isset( $full_filter['operator'] ) ? $full_filter['operator'] : '';
		$window   = $this->purchase_window( (array) $full_filter );

		// A row the save check would refuse matches nobody. So does every row until the index is complete: a half built index would give a wrong list.
		if ( 'purchased_products' !== $filter_name || '' !== $this->purchase_row_problem( (array) $filter_value, (array) $full_filter ) || ! $this->order_index_ready() ) {
			return '';
		}

		$tests = $this->product_tests( $ids );

		if ( 'all' === $operator ) {
			// Every product must have been bought inside the range, not necessarily in one order.
			$each = array();
			foreach ( $tests as $test ) {
				$each[] = 'c1.email IN ( ' . $this->purchaser_emails( $test, $window ) . ' )';
			}

			return implode( ' AND ', $each );
		}

		// "None of" also matches contacts who never ordered.
		return 'c1.email ' . ( 'none' === $operator ? 'NOT IN' : 'IN' ) . ' ( ' . $this->purchaser_emails( implode( ' OR ', $tests ), $window ) . ' )';
	}

	/**
	 * One prepared test on the lines alias `l` per picked product or variation.
	 *
	 * @param array $ids Product or variation ids.
	 * @return string[]
	 * @since 1.33.0
	 */
	private function product_tests( array $ids ) {
		global $wpdb;

		$tests = array();
		foreach ( array_values( array_unique( array_map( 'absint', $ids ) ) ) as $id ) {
			// A variation matches only itself; a parent matches every line of the product. Both use the (line_type, product_id) key.
			$type = get_post_type( $id );
			if ( ! $type ) {
				// Permanently deleted: it may have been a product or a variation. Post ids are unique, so matching either is exact.
				$tests[] = $wpdb->prepare( '( l.product_id = %d OR l.variation_id = %d )', $id, $id );
			} elseif ( 'product_variation' === $type ) {
				$tests[] = $wpdb->prepare( '( l.product_id = %d AND l.variation_id = %d )', WPMLHelper::default_lang_post_id( wp_get_post_parent_id( $id ), 'product' ), WPMLHelper::default_lang_post_id( $id, 'product_variation' ) );
			} else {
				$tests[] = $wpdb->prepare( 'l.product_id = %d', WPMLHelper::default_lang_post_id( $id, 'product' ) );
			}
		}

		return $tests;
	}

	/**
	 * Whether the builder may offer the purchased product row with a match type and a time range.
	 *
	 * An older Pro runs its own copy of the engine and would not understand that row, so the
	 * builder keeps the old row until the installed Pro hands every condition to this engine.
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	public static function purchaseTimeframeAvailable() {
		$pro = 'MailMintPro\\Mint\\Internal\\Admin\\Segmentation\\FilterSegmentContacts';

		return ! class_exists( $pro ) || ( method_exists( $pro, 'has_single_engine' ) && $pro::has_single_engine() );
	}

	/**
	 * What is wrong with a purchase row, in words the user can act on.
	 *
	 * @param array $values The picked ids, as sent.
	 * @param array $settings The row's `operator` and timeframe keys.
	 * @param array $words The field's label and what it picks: `label`, `one`, `many`.
	 * @return string The problem, or empty when the row is fine.
	 * @since 1.33.0
	 */
	private function purchase_row_problem( array $values, array $settings, array $words = array() ) {
		$words = $words + array(
			'label' => __( 'Purchased Products', 'mrm' ),
			'one'   => __( 'product', 'mrm' ),
			'many'  => __( 'products', 'mrm' ),
		);

		if ( ! isset( $settings['operator'] ) || ! in_array( $settings['operator'], array( 'any', 'all', 'none' ), true ) ) {
			/* translators: %s: the field's label, such as Purchased Products. */
			return sprintf( __( '%s: pick a match type (any of, all of, or none of).', 'mrm' ), $words['label'] );
		}

		if ( ! $values ) {
			/* translators: 1: the field's label, 2: what it picks, such as product. */
			return sprintf( __( '%1$s: pick at least one %2$s.', 'mrm' ), $words['label'], $words['one'] );
		}

		if ( count( $values ) > 50 ) {
			/* translators: 1: the field's label, 2: what it picks, such as products. */
			return sprintf( __( '%1$s: pick 50 %2$s or fewer.', 'mrm' ), $words['label'], $words['many'] );
		}

		foreach ( $values as $value ) {
			if ( ! is_scalar( $value ) || ! ctype_digit( (string) $value ) || (int) $value < 1 ) {
				/* translators: 1: the field's label, 2: what it picks, such as products. */
				return sprintf( __( '%1$s: one of the picked %2$s is not valid.', 'mrm' ), $words['label'], $words['many'] );
			}
		}

		if ( null === $this->purchase_window( $settings ) ) {
			/* translators: %s: the field's label, such as Purchased Products. */
			return sprintf( __( '%s: check the time range. The number must be a whole number from 1 to 3650, each date must be a real date, and the end date cannot be before the start date.', 'mrm' ), $words['label'] );
		}

		return '';
	}

	/**
	 * What is wrong with a row of one of the purchase conditions, in words the user can act on.
	 *
	 * @param string $condition The row's condition.
	 * @param array  $values The picked values, as sent.
	 * @param array  $settings The row's `operator` and timeframe keys.
	 * @return string The problem, or empty when the row is fine.
	 * @since 1.33.0
	 */
	private function purchase_problem( $condition, array $values, array $settings ) {
		if ( 'wc_purchased_category' === $condition ) {
			return $this->category_row_problem( $values, $settings );
		}

		if ( 'wc_purchased_tag' === $condition ) {
			return $this->purchase_row_problem(
				$values,
				$settings,
				array(
					'label' => __( 'Purchased Tags', 'mrm' ),
					'one'   => __( 'tag', 'mrm' ),
					'many'  => __( 'tags', 'mrm' ),
				)
			);
		}

		if ( 'wc_used_coupon' === $condition ) {
			return $this->coupon_row_problem( $values, $settings );
		}

		if ( isset( self::NUMBER_ROWS[ $condition ] ) ) {
			return $this->number_row_problem( $condition, $values, $settings );
		}

		if ( in_array( $condition, array( 'wc_payment_method', 'wc_order_status', 'wc_shipping_method' ), true ) ) {
			return $this->order_pick_problem( $condition, $values, $settings );
		}

		if ( 'wc_purchased_attribute' === $condition ) {
			return $this->purchase_row_problem(
				$values,
				$settings,
				array(
					'label' => __( 'Purchased Attributes', 'mrm' ),
					'one'   => __( 'attribute value', 'mrm' ),
					'many'  => __( 'attribute values', 'mrm' ),
				)
			);
		}

		if ( 'wc_billing_place' === $condition || 'wc_shipping_place' === $condition ) {
			return $this->place_row_problem( $condition, $settings );
		}

		if ( 'wc_refunded_order' === $condition ) {
			if ( ! isset( $settings['operator'] ) || ! in_array( $settings['operator'], array( 'is_exist', 'is_not_exist' ), true ) ) {
				return __( 'Refunded Order: pick whether the contact has a refunded order or not.', 'mrm' );
			}

			return null === $this->purchase_window( $settings ) ? __( 'Refunded Order: check the time range. The number must be a whole number from 1 to 3650, each date must be a real date, and the end date cannot be before the start date.', 'mrm' ) : '';
		}

		return $this->purchase_row_problem( $values, $settings );
	}

	/**
	 * What is wrong with a purchased categories row: the checks of every purchase row, then the
	 * number of categories the picks reach with their subcategories.
	 *
	 * @param array $values The picked category ids, as sent.
	 * @param array  $settings The row's `operator` and timeframe keys.
	 * @param string $label The field's label. Empty means Purchased Categories.
	 * @return string The problem, or empty when the row is fine.
	 * @since 1.33.0
	 */
	private function category_row_problem( array $values, array $settings, $label = '' ) {
		$label   = '' !== $label ? $label : __( 'Purchased Categories', 'mrm' );
		$problem = $this->purchase_row_problem(
			$values,
			$settings,
			array(
				'label' => $label,
				'one'   => __( 'category', 'mrm' ),
				'many'  => __( 'categories', 'mrm' ),
			)
		);
		if ( '' !== $problem ) {
			return $problem;
		}

		if ( count( array_unique( array_merge( array(), ...array_values( $this->term_groups( $values, 'product_cat' ) ) ) ) ) > self::MAX_CATEGORY_TERMS ) {
			/* translators: 1: the field's label, 2: the most categories a row may reach. */
			return sprintf( __( '%1$s: the picked categories and their subcategories add up to more than %2$d. Pick fewer or more specific categories.', 'mrm' ), $label, self::MAX_CATEGORY_TERMS );
		}

		return '';
	}

	/**
	 * What is wrong with a used coupons row. Coupons are picked by code, so the codes are checked as text.
	 *
	 * @param array $values The picked coupon codes, as sent.
	 * @param array $settings The row's `operator` and timeframe keys.
	 * @return string The problem, or empty when the row is fine.
	 * @since 1.33.0
	 */
	private function coupon_row_problem( array $values, array $settings ) {
		$words = array(
			'label' => __( 'Used Coupons', 'mrm' ),
			'one'   => __( 'coupon', 'mrm' ),
			'many'  => __( 'coupons', 'mrm' ),
		);

		foreach ( $values as $value ) {
			$code = is_scalar( $value ) ? self::coupon_code( $value ) : '';
			if ( '' === $code || strlen( $code ) > 100 ) {
				/* translators: %s: the field's label, Used Coupons. */
				return sprintf( __( '%s: one of the picked coupons is not valid.', 'mrm' ), $words['label'] );
			}
		}

		// The shared checks expect ids, so they get one stand in per code.
		return $this->purchase_row_problem( $values ? array_fill( 0, count( $values ), 1 ) : array(), $settings, $words );
	}

	/**
	 * A coupon code as the order index stores it.
	 *
	 * @param mixed $code The code as picked.
	 * @return string
	 * @since 1.33.0
	 */
	private static function coupon_code( $code ) {
		return function_exists( 'wc_strtolower' ) ? wc_strtolower( trim( (string) $code ) ) : strtolower( trim( (string) $code ) );
	}

	/**
	 * Each picked term in the default language, with its subcategories as they are today for a category.
	 *
	 * A term that no longer exists keeps an empty list, so it matches nothing.
	 *
	 * @param array  $values Picked term ids.
	 * @param string $taxonomy `product_cat` or `product_tag`.
	 * @return int[][] Picked id => term ids.
	 * @since 1.33.0
	 */
	private function term_groups( array $values, $taxonomy ) {
		$groups = array();
		foreach ( array_unique( array_map( 'absint', $values ) ) as $id ) {
			$id = WPMLHelper::default_lang_term_id( $id, $taxonomy );
			if ( ! $id || ! term_exists( $id, $taxonomy ) ) {
				$groups[ $id ] = array();
				continue;
			}

			$children      = 'product_cat' === $taxonomy ? get_term_children( $id, $taxonomy ) : array();
			$groups[ $id ] = array_values( array_unique( array_merge( array( $id ), is_array( $children ) ? array_map( 'intval', $children ) : array() ) ) );
		}

		return $groups;
	}

	/**
	 * Contacts who bought from the chosen categories or tags inside a time range, read from the
	 * order index joined with the terms each product has today.
	 *
	 * @param array  $filter_value Term ids.
	 * @param array  $full_filter The whole row: `operator` and the timeframe keys.
	 * @param string $taxonomy `product_cat` or `product_tag`.
	 * @return string SQL.
	 * @since 1.33.0
	 */
	private function term_purchase( array $filter_value, array $full_filter, $taxonomy ) {
		return $this->purchase_match( $this->term_tests( $filter_value, $taxonomy ), $full_filter, 'product' );
	}

	/**
	 * One test on the lines alias `l` per picked category or tag.
	 *
	 * @param array  $values Term ids.
	 * @param string $taxonomy `product_cat` or `product_tag`.
	 * @return string[]
	 * @since 1.33.0
	 */
	private function term_tests( array $values, $taxonomy ) {
		global $wpdb;

		$tests = array();
		foreach ( $this->term_groups( $values, $taxonomy ) as $terms ) {
			// Ids are joined, never compared as text, so the collation of WordPress's tables does not matter.
			$tests[] = $terms
				? $wpdb->prepare( "l.product_id IN ( SELECT tr.object_id FROM `{$wpdb->term_relationships}` AS tr INNER JOIN `{$wpdb->term_taxonomy}` AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tt.taxonomy = %s AND tt.term_id IN ( " . implode( ', ', array_map( 'intval', $terms ) ) . ' ) )', $taxonomy ) // phpcs:ignore WordPress.DB.PreparedSQL
				: '1 = 0';
		}

		return $tests;
	}

	/**
	 * Join the tests of each picked value with the row's match type.
	 *
	 * @param string[] $tests One prepared test on the lines alias `l` per picked value.
	 * @param array    $full_filter The whole row: `operator` and the timeframe keys.
	 * @param string   $line_type The kind of line the tests look at: `product`, `coupon`, `shipping` or `attribute`.
	 * @return string SQL.
	 * @since 1.33.0
	 */
	private function purchase_match( array $tests, array $full_filter, $line_type ) {
		$operator = isset( $full_filter['operator'] ) ? $full_filter['operator'] : '';
		$window   = $this->purchase_window( $full_filter );

		if ( 'all' === $operator ) {
			// Every value must be matched inside the range, not necessarily in one order.
			$each = array();
			foreach ( $tests as $test ) {
				$each[] = 'c1.email IN ( ' . $this->purchaser_emails( $test, $window, $line_type ) . ' )';
			}

			return implode( ' AND ', $each );
		}

		// "None of" also matches contacts who never ordered.
		return 'c1.email ' . ( 'none' === $operator ? 'NOT IN' : 'IN' ) . ' ( ' . $this->purchaser_emails( implode( ' OR ', $tests ), $window, $line_type ) . ' )';
	}

	/**
	 * Contacts who bought from the chosen categories inside a time range. A category covers its subcategories.
	 *
	 * @param string $filter_name Field name. Only `purchased_categories` is served.
	 * @param array  $filter_value Category ids.
	 * @param array  $full_filter The whole row: `operator` and the timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_purchased_category( $filter_name, $filter_value, $full_filter = array() ) {
		// As for products: a row the save check would refuse, or a half built index, matches nobody.
		if ( 'purchased_categories' !== $filter_name || '' !== $this->category_row_problem( (array) $filter_value, (array) $full_filter ) || ! $this->order_index_ready() ) {
			return '';
		}

		return $this->term_purchase( (array) $filter_value, (array) $full_filter, 'product_cat' );
	}

	/**
	 * Contacts who bought products with the chosen tags inside a time range.
	 *
	 * @param string $filter_name Field name. Only `purchased_tags` is served.
	 * @param array  $filter_value Tag ids.
	 * @param array  $full_filter The whole row: `operator` and the timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_purchased_tag( $filter_name, $filter_value, $full_filter = array() ) {
		if ( 'purchased_tags' !== $filter_name || '' !== $this->purchase_problem( 'wc_purchased_tag', (array) $filter_value, (array) $full_filter ) || ! $this->order_index_ready() ) {
			return '';
		}

		return $this->term_purchase( (array) $filter_value, (array) $full_filter, 'product_tag' );
	}

	/**
	 * Contacts who used the chosen coupon codes on an order inside a time range.
	 *
	 * Codes are matched as the index stores them, so a deleted coupon still matches its old orders.
	 *
	 * @param string $filter_name Field name. Only `used_coupons` is served.
	 * @param array  $filter_value Coupon codes.
	 * @param array  $full_filter The whole row: `operator` and the timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_used_coupon( $filter_name, $filter_value, $full_filter = array() ) {
		global $wpdb;

		if ( 'used_coupons' !== $filter_name || '' !== $this->coupon_row_problem( (array) $filter_value, (array) $full_filter ) || ! $this->order_index_ready() ) {
			return '';
		}

		$tests = array();
		foreach ( array_unique( array_map( array( __CLASS__, 'coupon_code' ), (array) $filter_value ) ) as $code ) {
			// Bound as text so the (line_type, code) key is used.
			$tests[] = $wpdb->prepare( 'l.code = %s', $code );
		}

		return $this->purchase_match( $tests, (array) $full_filter, 'coupon' );
	}

	/**
	 * What is wrong with a number row (Purchased N times, Single order value, Orders with a coupon).
	 *
	 * @param string $condition The row's condition.
	 * @param array  $values The picked products, for Purchased N times.
	 * @param array  $settings The row's number and timeframe keys.
	 * @return string The problem, or empty when the row is fine.
	 * @since 1.33.0
	 */
	private function number_row_problem( $condition, array $values, array $settings ) {
		$labels = array(
			'wc_product_purchase_count' => __( 'Purchased N Times', 'mrm' ),
			'wc_single_order_value'     => __( 'Single Order Value', 'mrm' ),
			'wc_coupon_order_count'     => __( 'Orders With a Coupon', 'mrm' ),
			'wc_viewed_product_count'   => __( 'Viewed Product N Times', 'mrm' ),
			'wc_funnel_revenue'         => __( 'Funnel Revenue', 'mrm' ),
			'wc_review_count'           => __( 'Number of Reviews', 'mrm' ),
			'wc_sub_renewals'           => __( 'Number of Renewals', 'mrm' ),
			'wc_awp_referrals'          => __( 'Number of Referrals', 'mrm' ),
			'wc_awp_earnings'           => __( 'Total Earnings', 'mrm' ),
			'wc_event_performed'        => __( 'Performed Event', 'mrm' ),
		);
		$label  = $labels[ $condition ];

		if ( 'wc_product_purchase_count' === $condition || 'wc_viewed_product_count' === $condition ) {
			// The product checks of every purchase row, with a stand in match type.
			$problem = $this->purchase_row_problem( $values, array( 'operator' => 'any' ) + $settings, array( 'label' => $label ) );
			if ( '' !== $problem ) {
				return $problem;
			}
		}

		$operator = isset( $settings['number_operator'] ) ? $settings['number_operator'] : '';
		if ( ! in_array( $operator, self::NUMBER_OPERATORS, true ) ) {
			/* translators: %s: the field's label. */
			return sprintf( __( '%s: pick how to compare the number.', 'mrm' ), $label );
		}

		$is_amount = 'amount' === self::NUMBER_ROWS[ $condition ];
		$number    = self::row_number( isset( $settings['number'] ) ? $settings['number'] : null, $is_amount );
		$end       = 'between_numbers' === $operator ? self::row_number( isset( $settings['number_end'] ) ? $settings['number_end'] : null, $is_amount ) : 0;
		if ( null === $number || null === $end ) {
			return $is_amount
				/* translators: %s: the field's label. */
				? sprintf( __( '%s: enter an amount from 0 to 1,000,000 with at most 2 decimals.', 'mrm' ), $label )
				/* translators: %s: the field's label. */
				: sprintf( __( '%s: enter a whole number from 0 to 1,000,000.', 'mrm' ), $label );
		}

		if ( 'between_numbers' === $operator && $end < $number ) {
			/* translators: %s: the field's label. */
			return sprintf( __( '%s: the second number cannot be smaller than the first.', 'mrm' ), $label );
		}

		if ( null === $this->purchase_window( $settings ) ) {
			/* translators: %s: the field's label. */
			return sprintf( __( '%s: check the time range. The number must be a whole number from 1 to 3650, each date must be a real date, and the end date cannot be before the start date.', 'mrm' ), $label );
		}

		return '';
	}

	/**
	 * A number from a row, or null when it is not one the row may hold.
	 *
	 * @param mixed $raw The number as sent.
	 * @param bool  $is_amount An amount may have 2 decimals; a count is a whole number.
	 * @return float|int|null
	 * @since 1.33.0
	 */
	private static function row_number( $raw, $is_amount ) {
		$raw = is_scalar( $raw ) ? trim( (string) $raw ) : '';
		if ( ! preg_match( $is_amount ? '/^\d{1,7}(\.\d{1,2})?$/' : '/^\d{1,7}$/', $raw ) ) {
			return null;
		}

		$number = $is_amount ? (float) $raw : (int) $raw;

		return $number <= 1000000 ? $number : null;
	}

	/**
	 * A comparison of a column with the row's number, prepared.
	 *
	 * @param string $column The SQL to compare.
	 * @param array  $full_filter The whole row, already checked.
	 * @param string $operator The number operator, or another one to use in its place.
	 * @return string
	 * @since 1.33.0
	 */
	private static function number_test( $column, array $full_filter, $operator ) {
		global $wpdb;

		$number = (float) $full_filter['number'];
		$end    = isset( $full_filter['number_end'] ) ? (float) $full_filter['number_end'] : 0;
		$signs  = array(
			'greater_than'   => '>',
			'less_than'      => '<',
			'equal'          => '=',
			'does_not_equal' => '<>',
			'at_least'       => '>=',
			'at_most'        => '<=',
		);

		if ( 'between_numbers' === $operator ) {
			return $wpdb->prepare( "{$column} BETWEEN %f AND %f", $number, $end ); // phpcs:ignore WordPress.DB.PreparedSQL
		}

		return $wpdb->prepare( "{$column} {$signs[ $operator ]} %f", $number ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Whether a count of 0 passes the row's comparison, so contacts with no matching order belong in.
	 *
	 * @param array $full_filter The whole row, already checked.
	 * @return bool
	 * @since 1.33.0
	 */
	private static function zero_passes( array $full_filter ) {
		$number = (float) $full_filter['number'];
		$end    = isset( $full_filter['number_end'] ) ? (float) $full_filter['number_end'] : 0;

		switch ( $full_filter['number_operator'] ) {
			case 'greater_than':
				return 0 > $number;
			case 'less_than':
				return 0 < $number;
			case 'equal':
			case 'at_most':
				return 0 <= $number && ( 'at_most' === $full_filter['number_operator'] || 0.0 === $number );
			case 'does_not_equal':
				return 0.0 !== $number;
			case 'at_least':
				return 0.0 === $number;
			case 'between_numbers':
				return 0.0 === $number;
		}

		return false;
	}

	/**
	 * Contacts whose number of matching orders passes the row's comparison. A contact with no
	 * matching order has a count of 0. An order counts once for a contact, even when it carries the
	 * contact's email as both billing and account email.
	 *
	 * @param string $order_test Prepared SQL on the orders alias `o`: which orders count.
	 * @param array  $full_filter The whole row, already checked.
	 * @return string SQL.
	 * @since 1.33.0
	 */
	private function order_count_match( $order_test, array $full_filter ) {
		global $wpdb;

		$orders   = $wpdb->prefix . WCOrderIndexSchema::$table_name;
		$matching = "FROM `{$orders}` AS o WHERE o.parent_id = 0 AND " . CountedStatuses::sql( 'o' ) . $this->purchase_window( $full_filter ) . " AND ( {$order_test} )";
		$counts   = "SELECT e.email, COUNT(*) AS n FROM ( SELECT o.billing_email AS email, o.order_id {$matching} UNION SELECT o.account_email AS email, o.order_id {$matching} ) AS e WHERE e.email <> '' GROUP BY e.email";
		$passing  = 'c1.email IN ( SELECT c.email FROM ( ' . $counts . ' ) AS c WHERE ' . self::number_test( 'c.n', $full_filter, $full_filter['number_operator'] ) . ' )';

		if ( ! self::zero_passes( $full_filter ) ) {
			return $passing;
		}

		return "( {$passing} OR c1.email NOT IN ( SELECT c.email FROM ( {$counts} ) AS c ) )";
	}

	/**
	 * Contacts who bought one of the chosen products in a number of orders that passes the comparison.
	 *
	 * @param string $filter_name Field name. Only `product_purchase_count` is served.
	 * @param array  $filter_value Product or variation ids.
	 * @param array  $full_filter The whole row: number and timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_product_purchase_count( $filter_name, $filter_value, $full_filter = array() ) {
		global $wpdb;

		if ( 'product_purchase_count' !== $filter_name || '' !== $this->number_row_problem( 'wc_product_purchase_count', (array) $filter_value, (array) $full_filter ) || ! $this->order_index_ready() ) {
			return '';
		}

		$lines = $wpdb->prefix . WCOrderIndexSchema::$lines_table_name;
		$tests = $this->product_tests( (array) $filter_value );

		return $this->order_count_match( "EXISTS ( SELECT 1 FROM `{$lines}` AS l WHERE l.order_id = o.order_id AND l.line_type = 'product' AND ( " . implode( ' OR ', $tests ) . ' ) )', (array) $full_filter );
	}

	/**
	 * Contacts with orders that used a coupon, in a number that passes the comparison.
	 *
	 * @param string $filter_name Field name. Only `coupon_order_count` is served.
	 * @param array  $filter_value Unused: the row picks nothing.
	 * @param array  $full_filter The whole row: number and timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_coupon_order_count( $filter_name, $filter_value, $full_filter = array() ) {
		global $wpdb;

		if ( 'coupon_order_count' !== $filter_name || '' !== $this->number_row_problem( 'wc_coupon_order_count', array(), (array) $full_filter ) || ! $this->order_index_ready() ) {
			return '';
		}

		$lines = $wpdb->prefix . WCOrderIndexSchema::$lines_table_name;

		return $this->order_count_match( "EXISTS ( SELECT 1 FROM `{$lines}` AS l WHERE l.order_id = o.order_id AND l.line_type = 'coupon' )", (array) $full_filter );
	}

	/**
	 * Contacts with an order whose value after refunds passes the comparison. "Does not equal" means
	 * no order equals the amount, so it also takes contacts with no orders. Amounts are compared in
	 * each order's own currency.
	 *
	 * @param string $filter_name Field name. Only `single_order_value` is served.
	 * @param array  $filter_value Unused: the row picks nothing.
	 * @param array  $full_filter The whole row: number and timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_single_order_value( $filter_name, $filter_value, $full_filter = array() ) {
		global $wpdb;

		if ( 'single_order_value' !== $filter_name || '' !== $this->number_row_problem( 'wc_single_order_value', array(), (array) $full_filter ) || ! $this->order_index_ready() ) {
			return '';
		}

		$orders   = $wpdb->prefix . WCOrderIndexSchema::$table_name;
		$negate   = 'does_not_equal' === $full_filter['number_operator'];
		$value    = self::number_test( '( o.total - o.refunded_total )', (array) $full_filter, $negate ? 'equal' : $full_filter['number_operator'] );
		$matching = "FROM `{$orders}` AS o WHERE " . CountedStatuses::sql( 'o' ) . $this->purchase_window( (array) $full_filter ) . " AND {$value}";
		$emails   = "SELECT e.email FROM ( SELECT o.billing_email AS email {$matching} UNION SELECT o.account_email AS email {$matching} ) AS e WHERE e.email <> ''";

		return 'c1.email ' . ( $negate ? 'NOT IN' : 'IN' ) . " ( {$emails} )";
	}

	/**
	 * What is wrong with a payment method or order status row. Both pick text ids and offer "any of" and "none of".
	 *
	 * @param string $condition `wc_payment_method` or `wc_order_status`.
	 * @param array  $values The picked ids, as sent.
	 * @param array  $settings The row's `operator` and timeframe keys.
	 * @return string The problem, or empty when the row is fine.
	 * @since 1.33.0
	 */
	private function order_pick_problem( $condition, array $values, array $settings ) {
		$all_words = array(
			'wc_payment_method'  => array(
				'label' => __( 'Payment Method', 'mrm' ),
				'one'   => __( 'payment method', 'mrm' ),
				'many'  => __( 'payment methods', 'mrm' ),
			),
			'wc_order_status'    => array(
				'label' => __( 'Order Status', 'mrm' ),
				'one'   => __( 'status', 'mrm' ),
				'many'  => __( 'statuses', 'mrm' ),
			),
			'wc_shipping_method' => array(
				'label' => __( 'Shipping Method', 'mrm' ),
				'one'   => __( 'shipping method', 'mrm' ),
				'many'  => __( 'shipping methods', 'mrm' ),
			),
		);
		$words     = $all_words[ $condition ];

		if ( ! isset( $settings['operator'] ) || ! in_array( $settings['operator'], array( 'any', 'none' ), true ) ) {
			/* translators: %s: the field's label. */
			return sprintf( __( '%s: pick a match type (any of or none of).', 'mrm' ), $words['label'] );
		}

		foreach ( $values as $value ) {
			$id = is_scalar( $value ) ? self::order_pick_id( $condition, $value ) : '';
			if ( '' === $id || strlen( $id ) > 100 ) {
				/* translators: 1: the field's label, 2: what it picks, such as payment methods. */
				return sprintf( __( '%1$s: one of the picked %2$s is not valid.', 'mrm' ), $words['label'], $words['many'] );
			}
		}

		// The shared checks expect ids, so they get one stand in per pick.
		return $this->purchase_row_problem( $values ? array_fill( 0, count( $values ), 1 ) : array(), $settings, $words );
	}

	/**
	 * A picked payment method or status as the order index stores it: statuses without the `wc-` prefix.
	 *
	 * @param string $condition `wc_payment_method` or `wc_order_status`.
	 * @param mixed  $value The id as picked.
	 * @return string
	 * @since 1.33.0
	 */
	private static function order_pick_id( $condition, $value ) {
		$id = trim( (string) $value );

		return 'wc_order_status' === $condition && 0 === strpos( $id, 'wc-' ) ? substr( $id, 3 ) : $id;
	}

	/**
	 * The emails of every order that passes a test, by billing and account email.
	 *
	 * @param string $order_test Prepared SQL on the orders alias `o`, starting with the first test (no AND).
	 * @return string SQL that selects one `email` column.
	 * @since 1.33.0
	 */
	private function order_emails( $order_test ) {
		global $wpdb;

		$orders   = $wpdb->prefix . WCOrderIndexSchema::$table_name;
		$matching = "FROM `{$orders}` AS o WHERE {$order_test}";

		return "SELECT e.email FROM ( SELECT o.billing_email AS email {$matching} UNION SELECT o.account_email AS email {$matching} ) AS e WHERE e.email <> ''";
	}

	/**
	 * Contacts with a counted order paid by one of the chosen payment methods inside a time range.
	 *
	 * @param string $filter_name Field name. Only `payment_method` is served.
	 * @param array  $filter_value Payment gateway ids.
	 * @param array  $full_filter The whole row: `operator` and the timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_payment_method( $filter_name, $filter_value, $full_filter = array() ) {
		return $this->order_pick_match( 'wc_payment_method', 'payment_method', $filter_name, (array) $filter_value, (array) $full_filter, true );
	}

	/**
	 * Contacts with an order in one of the chosen statuses inside a time range. Every indexed order
	 * counts here, whatever the counted statuses setting says: that is the point of this condition.
	 *
	 * @param string $filter_name Field name. Only `order_status` is served.
	 * @param array  $filter_value Statuses, with or without the `wc-` prefix.
	 * @param array  $full_filter The whole row: `operator` and the timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_order_status( $filter_name, $filter_value, $full_filter = array() ) {
		return $this->order_pick_match( 'wc_order_status', 'order_status', $filter_name, (array) $filter_value, (array) $full_filter, false );
	}

	/**
	 * Shared by the payment method and order status rows: one column of the order row against the picks.
	 *
	 * @param string $condition The row's condition.
	 * @param string $field The field the condition serves.
	 * @param string $filter_name The row's field.
	 * @param array  $filter_value The picked ids.
	 * @param array  $full_filter The whole row.
	 * @param bool   $counted_only Whether only counted orders are looked at.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function order_pick_match( $condition, $field, $filter_name, array $filter_value, array $full_filter, $counted_only ) {
		global $wpdb;

		if ( $field !== $filter_name || '' !== $this->order_pick_problem( $condition, $filter_value, $full_filter ) || ! $this->order_index_ready() ) {
			return '';
		}

		$ids = array();
		foreach ( $filter_value as $value ) {
			$ids[] = self::order_pick_id( $condition, $value );
		}
		$ids    = array_values( array_unique( $ids ) );
		$column = 'wc_payment_method' === $condition ? 'o.payment_method' : 'o.status';
		$test   = $wpdb->prepare( "{$column} IN ( " . implode( ', ', array_fill( 0, count( $ids ), '%s' ) ) . ' )', $ids ); // phpcs:ignore WordPress.DB.PreparedSQL
		$test  .= ( $counted_only ? ' AND ' . CountedStatuses::sql( 'o' ) : '' ) . $this->purchase_window( $full_filter );

		return 'c1.email ' . ( 'none' === $full_filter['operator'] ? 'NOT IN' : 'IN' ) . ' ( ' . $this->order_emails( $test ) . ' )';
	}

	/**
	 * Contacts with (or without) an order that was refunded, in full or in part, inside a time range.
	 * Every indexed order counts, and the time range is the day the order was placed.
	 *
	 * @param string $filter_name Field name. Only `refunded_order` is served.
	 * @param array  $filter_value Unused: the row picks nothing.
	 * @param array  $full_filter The whole row: `operator` and the timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_refunded_order( $filter_name, $filter_value, $full_filter = array() ) {
		if ( 'refunded_order' !== $filter_name || '' !== $this->purchase_problem( 'wc_refunded_order', array(), (array) $full_filter ) || ! $this->order_index_ready() ) {
			return '';
		}

		$emails = $this->order_emails( 'o.refunded_total > 0' . $this->purchase_window( (array) $full_filter ) );

		return 'c1.email ' . ( 'is_not_exist' === $full_filter['operator'] ? 'NOT IN' : 'IN' ) . " ( {$emails} )";
	}

	/**
	 * Contacts whose counted orders were shipped by one of the chosen methods inside a time range.
	 * The id is the method type (for example `flat_rate`), so two zones' flat rates are one value.
	 *
	 * @param string $filter_name Field name. Only `shipping_method` is served.
	 * @param array  $filter_value Shipping method ids.
	 * @param array  $full_filter The whole row: `operator` and the timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_shipping_method( $filter_name, $filter_value, $full_filter = array() ) {
		global $wpdb;

		// Orders indexed before 1.21.0 have no shipping lines until the fill pass is done.
		if ( 'shipping_method' !== $filter_name || '' !== $this->order_pick_problem( 'wc_shipping_method', (array) $filter_value, (array) $full_filter ) || ! $this->order_index_ready( true ) ) {
			return '';
		}

		$tests = array();
		foreach ( array_unique( array_map( 'strval', (array) $filter_value ) ) as $id ) {
			// The same form the save check accepted, so a stray space cannot match nobody.
			$tests[] = $wpdb->prepare( 'l.code = %s', self::order_pick_id( 'wc_shipping_method', $id ) );
		}

		return $this->purchase_match( $tests, (array) $full_filter, 'shipping' );
	}

	/**
	 * Contacts who bought one of the chosen attribute values (global attributes) inside a time range.
	 *
	 * @param string $filter_name Field name. Only `purchased_attributes` is served.
	 * @param array  $filter_value `term_taxonomy_id` values.
	 * @param array  $full_filter The whole row: `operator` and the timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_purchased_attribute( $filter_name, $filter_value, $full_filter = array() ) {
		global $wpdb;

		if ( 'purchased_attributes' !== $filter_name || '' !== $this->purchase_problem( 'wc_purchased_attribute', (array) $filter_value, (array) $full_filter ) || ! $this->order_index_ready( true ) ) {
			return '';
		}

		$tests = array();
		foreach ( array_unique( array_map( 'absint', (array) $filter_value ) ) as $id ) {
			// The code column is text: binding the id as text lets the (line_type, code) key be used.
			$tests[] = $wpdb->prepare( 'l.code = %s', (string) $id );
		}

		return $this->purchase_match( $tests, (array) $full_filter, 'attribute' );
	}

	/**
	 * What is wrong with a billing or shipping place row.
	 *
	 * @param string $condition `wc_billing_place` or `wc_shipping_place`.
	 * @param array  $settings The row's `operator`, place lists and timeframe keys.
	 * @return string The problem, or empty when the row is fine.
	 * @since 1.33.0
	 */
	private function place_row_problem( $condition, array $settings ) {
		$label = 'wc_billing_place' === $condition ? __( 'Billing Place', 'mrm' ) : __( 'Shipping Place', 'mrm' );

		if ( ! isset( $settings['operator'] ) || ! in_array( $settings['operator'], array( 'any', 'none' ), true ) ) {
			/* translators: %s: the field's label. */
			return sprintf( __( '%s: pick a match type (any of or none of).', 'mrm' ), $label );
		}

		foreach ( array( 'countries', 'states', 'cities', 'postcodes' ) as $key ) {
			$list = isset( $settings[ $key ] ) ? $settings[ $key ] : array();
			foreach ( is_array( $list ) ? $list : array( null ) as $item ) {
				// An empty entry would be dropped and widen the row, so it is refused.
				if ( ! is_scalar( $item ) || '' === trim( (string) $item ) || ( 'countries' === $key && ! preg_match( '/^[A-Za-z]{2}$/', (string) $item ) ) ) {
					/* translators: %s: the field's label. */
					return sprintf( __( '%s: one of the places is not valid.', 'mrm' ), $label );
				}
			}
		}

		$countries = isset( $settings['countries'] ) ? count( $settings['countries'] ) : 0;
		if ( $countries < 1 || $countries > 50 ) {
			/* translators: %s: the field's label. */
			return sprintf( __( '%s: pick from 1 to 50 countries.', 'mrm' ), $label );
		}

		if ( ! empty( $settings['states'] ) && $countries > 1 ) {
			/* translators: %s: the field's label. */
			return sprintf( __( '%s: states can only be picked with one country.', 'mrm' ), $label );
		}

		foreach ( array( 'cities', 'postcodes' ) as $key ) {
			if ( isset( $settings[ $key ] ) && count( $settings[ $key ] ) > 20 ) {
				/* translators: %s: the field's label. */
				return sprintf( __( '%s: enter at most 20 cities and 20 postcodes.', 'mrm' ), $label );
			}
		}

		/* translators: %s: the field's label. */
		return null === $this->purchase_window( $settings ) ? sprintf( __( '%s: check the time range. The number must be a whole number from 1 to 3650, each date must be a real date, and the end date cannot be before the start date.', 'mrm' ), $label ) : '';
	}

	/**
	 * Contacts with a counted order billed or shipped to a place inside a time range. Every filled
	 * part of the row must match that order's own address.
	 *
	 * @param string $type `billing` or `shipping`.
	 * @param string $filter_name The row's field.
	 * @param array  $full_filter The whole row.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function place_match( $type, $filter_name, array $full_filter ) {
		global $wpdb;

		// Orders indexed before 1.21.0 have no address until the fill pass is done.
		if ( "{$type}_place" !== $filter_name || '' !== $this->place_row_problem( "wc_{$type}_place", $full_filter ) || ! $this->order_index_ready( true ) ) {
			return '';
		}

		// Each value is brought to the form OrderIndexer::place() stores.
		$countries = array_map( 'strtoupper', array_values( $full_filter['countries'] ) );
		$parts     = array( 'country' => $countries );

		if ( ! empty( $full_filter['states'] ) ) {
			$listed         = function_exists( 'WC' ) && WC()->countries ? (array) WC()->countries->get_states( $countries[0] ) : array();
			$parts['state'] = array();
			foreach ( $full_filter['states'] as $state ) {
				$state            = trim( (string) $state );
				$parts['state'][] = isset( $listed[ $state ] ) ? $state : mb_substr( mb_strtolower( $state ), 0, 100 );
			}
		}

		if ( ! empty( $full_filter['cities'] ) ) {
			foreach ( $full_filter['cities'] as $city ) {
				$parts['city'][] = mb_substr( mb_strtolower( trim( (string) $city ) ), 0, 100 );
			}
		}

		$tests = array();
		foreach ( $parts as $part => $values ) {
			$tests[] = $wpdb->prepare( "o.{$type}_{$part} IN ( " . implode( ', ', array_fill( 0, count( $values ), '%s' ) ) . ' )', $values ); // phpcs:ignore WordPress.DB.PreparedSQL
		}

		if ( ! empty( $full_filter['postcodes'] ) ) {
			$starts = array();
			foreach ( $full_filter['postcodes'] as $postcode ) {
				$postcode = strtoupper( preg_replace( '/\s+/', '', (string) $postcode ) );
				$starts[] = $wpdb->prepare( "o.{$type}_postcode LIKE %s", $wpdb->esc_like( $postcode ) . '%' ); // phpcs:ignore WordPress.DB.PreparedSQL
			}
			$tests[] = '( ' . implode( ' OR ', $starts ) . ' )';
		}

		$test = implode( ' AND ', $tests ) . ' AND ' . CountedStatuses::sql( 'o' ) . $this->purchase_window( $full_filter );

		return 'c1.email ' . ( 'none' === $full_filter['operator'] ? 'NOT IN' : 'IN' ) . ' ( ' . $this->order_emails( $test ) . ' )';
	}

	/**
	 * Contacts by the billing address of their orders.
	 *
	 * @param string $filter_name Field name. Only `billing_place` is served.
	 * @param array  $filter_value Unused: the row keeps its picks in its own keys.
	 * @param array  $full_filter The whole row.
	 * @return string
	 * @since 1.33.0
	 */
	private function wc_billing_place( $filter_name, $filter_value, $full_filter = array() ) {
		return $this->place_match( 'billing', $filter_name, (array) $full_filter );
	}

	/**
	 * Contacts by the shipping address of their orders. A virtual order has none, so it never matches.
	 *
	 * @param string $filter_name Field name. Only `shipping_place` is served.
	 * @param array  $filter_value Unused: the row keeps its picks in its own keys.
	 * @param array  $full_filter The whole row.
	 * @return string
	 * @since 1.33.0
	 */
	private function wc_shipping_place( $filter_name, $filter_value, $full_filter = array() ) {
		return $this->place_match( 'shipping', $filter_name, (array) $full_filter );
	}

	/**
	 * Whether the builder may offer the purchase conditions of spec 0006 and a segment may save them.
	 *
	 * Pro saves segments and its AI tool writes rows, so both need the Pro release that knows them.
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	public static function purchaseFiltersAvailable() {
		$pro = 'MailMintPro\\Mint\\Internal\\Admin\\Segmentation\\FilterSegmentContacts';

		return class_exists( $pro ) && method_exists( $pro, 'supports_purchase_filters' ) && $pro::supports_purchase_filters() && self::purchaseTimeframeAvailable();
	}

	/**
	 * The emails of everyone with a counted order that holds one of the products.
	 *
	 * @param string $product_tests Prepared tests on the lines alias `l`, joined with OR.
	 * @param string $window Prepared time range on `o.created_gmt`, or empty.
	 * @param string $line_type The kind of line the tests look at: `product`, `coupon`, `shipping` or `attribute`.
	 * @return string SQL that selects one `email` column.
	 * @since 1.33.0
	 */
	private function purchaser_emails( $product_tests, $window, $line_type = 'product' ) {
		global $wpdb;

		$orders   = $wpdb->prefix . WCOrderIndexSchema::$table_name;
		$lines    = $wpdb->prefix . WCOrderIndexSchema::$lines_table_name;
		$matching = "FROM `{$lines}` AS l INNER JOIN `{$orders}` AS o ON o.order_id = l.order_id WHERE l.line_type = '" . ( in_array( $line_type, array( 'coupon', 'shipping', 'attribute' ), true ) ? $line_type : 'product' ) . "' AND ( {$product_tests} ) AND " . CountedStatuses::sql( 'o' ) . $window;

		// The emails are found once, as a derived table. Written as "email IN ( ... UNION ... )" MySQL runs the union once per contact.
		return "SELECT e.email FROM ( SELECT o.billing_email AS email {$matching} UNION SELECT o.account_email AS email {$matching} ) AS e WHERE e.email <> ''";
	}

	/**
	 * Whether funnel rows run: the installed Pro must say it records funnel events.
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	public static function funnelFiltersAvailable() {
		$pro = 'MailMintPro\\Mint\\Internal\\Admin\\Segmentation\\FilterSegmentContacts';

		return class_exists( $pro ) && method_exists( $pro, 'supports_funnel_filters' ) && $pro::supports_funnel_filters() && self::purchaseTimeframeAvailable();
	}

	/**
	 * What is wrong with a funnel row.
	 *
	 * @param string $condition One of the `FUNNEL_FILTERS`.
	 * @param array  $values Picked funnel ids.
	 * @param array  $settings The row's keys.
	 * @return string The problem, or empty when the row is fine.
	 * @since 1.33.0
	 */
	private function funnel_row_problem( $condition, array $values, array $settings ) {
		if ( 'wc_funnel_offer' === $condition || 'wc_funnel_rejected' === $condition ) {
			if ( ! isset( $settings['operator'] ) || ! in_array( $settings['operator'], array( 'yes', 'no' ), true ) ) {
				return __( 'Accepted offer: pick yes or no.', 'mrm' );
			}
			$step = isset( $settings['step'] ) ? $settings['step'] : '';
			$funnel = isset( $settings['funnel'] ) ? $settings['funnel'] : '';
			// A refusal can be asked about in any funnel, with no step then.
			$any = 'wc_funnel_rejected' === $condition && '' === $funnel && ( '' === $step || null === $step );
			if ( ! $any && ( ! self::is_id( $funnel ) || ( '' !== $step && null !== $step && ! self::is_id( $step ) ) ) ) {
				return __( 'Accepted offer: pick a funnel, and a step or none.', 'mrm' );
			}

			return null === $this->purchase_window( $settings ) ? __( 'Accepted offer: check the time range. The number must be a whole number from 1 to 3650, each date must be a real date, and the end date cannot be before the start date.', 'mrm' ) : '';
		}

		if ( 'wc_funnel_revenue' === $condition ) {
			// Funnels narrow the sum; none picked means every funnel.
			if ( count( $values ) > 50 || count( array_filter( $values, array( __CLASS__, 'is_id' ) ) ) !== count( $values ) ) {
				return __( 'Funnel Revenue: pick up to 50 funnels, or none.', 'mrm' );
			}

			return $this->number_row_problem( $condition, $values, $settings );
		}

		if ( 'wc_funnel_not_bought' === $condition ) {
			if ( ! isset( $settings['operator'] ) || ! in_array( $settings['operator'], array( 'any', 'none' ), true ) ) {
				return __( 'Entered Funnel, Did Not Buy: pick "any of" or "none of".', 'mrm' );
			}
			$problem = $this->purchase_row_problem( $values, array( 'operator' => 'any' ) + $settings, array( 'label' => __( 'Entered Funnel, Did Not Buy', 'mrm' ) ) );
			if ( '' !== $problem ) {
				return $problem;
			}
			$days = isset( $settings['days'] ) && self::is_id( $settings['days'] ) ? (int) $settings['days'] : 0;

			return $days >= 1 && $days <= 365 ? '' : __( 'Entered Funnel, Did Not Buy: enter a whole number of days from 1 to 365.', 'mrm' );
		}

		if ( 'wc_funnel_step' === $condition ) {
			if ( ! isset( $settings['operator'] ) || ! in_array( $settings['operator'], array( 'reached', 'not_reached' ), true ) ) {
				return __( 'Reached Funnel Step: pick reached or not reached.', 'mrm' );
			}
			if ( ! self::is_id( isset( $settings['funnel'] ) ? $settings['funnel'] : '' ) || ! self::is_id( isset( $settings['step'] ) ? $settings['step'] : '' ) ) {
				return __( 'Reached Funnel Step: pick a funnel and a step.', 'mrm' );
			}

			return null === $this->purchase_window( $settings ) ? __( 'Reached Funnel Step: check the time range. The number must be a whole number from 1 to 3650, each date must be a real date, and the end date cannot be before the start date.', 'mrm' ) : '';
		}

		if ( 'wc_funnel_entered' === $condition ) {
			return $this->purchase_row_problem(
				$values,
				$settings,
				array(
					'label' => __( 'Entered Funnel', 'mrm' ),
					'one'   => __( 'funnel', 'mrm' ),
					'many'  => __( 'funnels', 'mrm' ),
				)
			);
		}

		return $this->purchase_row_problem(
			$values,
			$settings,
			array(
				'label' => __( 'Purchased Through Funnel', 'mrm' ),
				'one'   => __( 'funnel', 'mrm' ),
				'many'  => __( 'funnels', 'mrm' ),
			)
		);
	}

	/**
	 * Whether a value is a positive whole number.
	 *
	 * @param mixed $value As sent.
	 * @return bool
	 * @since 1.33.0
	 */
	private static function is_id( $value ) {
		return is_scalar( $value ) && ctype_digit( (string) $value ) && (int) $value > 0;
	}

	/**
	 * Whether a funnel row can run: Pro supports it, its table exists and past events are read. A row
	 * that cannot says so, and the membership sweep then skips its segment.
	 *
	 * @param bool $orders True when the row also reads the order index.
	 * @return bool
	 * @since 1.33.0
	 */
	private function funnel_ready( $orders ) {
		$fill  = get_option( 'mint_funnel_fill' );
		$ready = self::funnelFiltersAvailable() && 'yes' === get_option( 'mint_pro_funnel_table_ready' ) && ! empty( $fill['status'] ) && 'done' === $fill['status'] && ( ! $orders || OrderIndexBuilder::is_complete() );
		if ( ! $ready ) {
			$this->segment_row_failed = true;
		}

		return $ready;
	}

	/**
	 * Contacts who entered the picked funnels. The time range is on the first thing they did there.
	 *
	 * @param string $filter_name Field name. Only `funnel_entered` is served.
	 * @param array  $filter_value Funnel ids.
	 * @param array  $full_filter The whole row: `operator` and the timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_funnel_entered( $filter_name, $filter_value, $full_filter = array() ) {
		global $wpdb;

		$values      = (array) $filter_value;
		$full_filter = (array) $full_filter;
		if ( ! $this->funnel_ready( false ) || 'funnel_entered' !== $filter_name || '' !== $this->funnel_row_problem( 'wc_funnel_entered', $values, $full_filter ) ) {
			return '';
		}

		$events = $wpdb->prefix . 'mint_funnel_events';
		$window = $this->purchase_window( $full_filter, 'MIN( e.created_gmt )' );
		$list   = array();
		foreach ( array_unique( array_map( 'absint', $values ) ) as $id ) {
			$list[] = "SELECT e.email FROM `{$events}` AS e WHERE " . $wpdb->prepare( 'e.funnel_id = %d', $id ) . " GROUP BY e.email HAVING 1 = 1{$window}";
		}

		return self::email_lists_match( $list, $full_filter['operator'] );
	}

	/**
	 * Contacts who saw a funnel step, or entered its funnel and did not. Visits come from browse
	 * tracking, so the time range is on the visit.
	 *
	 * @param string $filter_name Field name. Only `funnel_step` is served.
	 * @param array  $filter_value Unused.
	 * @param array  $full_filter The whole row: `funnel`, `step`, `operator` and the timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_funnel_step( $filter_name, $filter_value, $full_filter = array() ) {
		global $wpdb;

		$full_filter = (array) $full_filter;
		if ( ! $this->funnel_ready( false ) || 'funnel_step' !== $filter_name || '' !== $this->funnel_row_problem( 'wc_funnel_step', array(), $full_filter ) ) {
			return '';
		}

		$events  = $wpdb->prefix . 'mint_funnel_events';
		$window  = $this->purchase_window( $full_filter, 'e.created_gmt' );
		$in      = "SELECT e.email FROM `{$events}` AS e WHERE " . $wpdb->prepare( 'e.funnel_id = %d', $full_filter['funnel'] );
		$reached = $in . " AND e.type = 'step' AND " . $wpdb->prepare( 'e.step_id = %d', $full_filter['step'] ) . $window;

		if ( 'reached' === $full_filter['operator'] ) {
			return self::email_lists_match( array( $reached ), 'any' );
		}

		return self::email_lists_match( array( $in ), 'any' ) . ' AND ' . self::email_lists_match( array( $reached ), 'none' );
	}

	/**
	 * Contacts who first entered a funnel at least N days ago and have no counted order for it since.
	 *
	 * @param string $filter_name Field name. Only `funnel_not_bought` is served.
	 * @param array  $filter_value Funnel ids.
	 * @param array  $full_filter The whole row: `operator` and `days`.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_funnel_not_bought( $filter_name, $filter_value, $full_filter = array() ) {
		global $wpdb;

		$values      = (array) $filter_value;
		$full_filter = (array) $full_filter;
		if ( ! $this->funnel_ready( true ) || 'funnel_not_bought' !== $filter_name || '' !== $this->funnel_row_problem( 'wc_funnel_not_bought', $values, $full_filter ) ) {
			return '';
		}

		$events = $wpdb->prefix . 'mint_funnel_events';
		$orders = $wpdb->prefix . WCOrderIndexSchema::$table_name;
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - (int) $full_filter['days'] * DAY_IN_SECONDS );
		$list   = array();
		foreach ( array_unique( array_map( 'absint', $values ) ) as $id ) {
			$entered = "SELECT e.email, MIN( e.created_gmt ) AS entered FROM `{$events}` AS e WHERE " . $wpdb->prepare( 'e.funnel_id = %d', $id ) . ' GROUP BY e.email HAVING MIN( e.created_gmt ) <= ' . $wpdb->prepare( '%s', $cutoff );
			$bought  = "SELECT e.email, MAX( o.created_gmt ) AS bought FROM `{$events}` AS e INNER JOIN `{$orders}` AS o ON o.order_id = e.order_id WHERE e.type = 'purchase' AND " . $wpdb->prepare( 'e.funnel_id = %d', $id ) . ' AND ' . CountedStatuses::sql( 'o' ) . ' GROUP BY e.email';
			$list[]  = "SELECT a.email FROM ( {$entered} ) AS a LEFT JOIN ( {$bought} ) AS b ON b.email = a.email WHERE b.bought IS NULL OR b.bought < a.entered";
		}

		return self::email_lists_match( $list, $full_filter['operator'] );
	}

	/**
	 * Join one email list per pick with the row's match type.
	 *
	 * @param string[] $lists One query returning emails per funnel.
	 * @param string   $operator `any`, `all` or `none`.
	 * @return string
	 * @since 1.33.0
	 */
	private static function email_lists_match( array $lists, $operator, $wrap = true ) {
		$each = array();
		foreach ( $lists as $list ) {
			// Wrapped, so a list may hold a UNION. A list with a COLLATE must not be: MySQL 8.4 then drops the test from a SELECT * (spec 0010).
			$each[] = $wrap ? "c1.email IN ( SELECT f.email FROM ( {$list} ) AS f )" : "c1.email IN ( {$list} )";
		}

		if ( 'all' === $operator ) {
			return implode( ' AND ', $each );
		}

		$any = '( ' . implode( ' OR ', $each ) . ' )';

		return 'none' === $operator ? "NOT {$any}" : $any;
	}

	/**
	 * Funnel events joined to their counted orders, on the aliases `e` and `o`.
	 *
	 * Pro creates the table, fills it from past orders and says so in options. Until then, and until
	 * the order index is complete, no funnel row can run.
	 *
	 * @return string SQL that starts with `FROM`, or empty when funnel rows cannot run.
	 * @since 1.33.0
	 */
	private function funnel_source() {
		global $wpdb;

		if ( ! $this->funnel_ready( true ) ) {
			return '';
		}

		$events = $wpdb->prefix . 'mint_funnel_events';
		$orders = $wpdb->prefix . WCOrderIndexSchema::$table_name;

		return "FROM `{$events}` AS e INNER JOIN `{$orders}` AS o ON o.order_id = e.order_id WHERE " . CountedStatuses::sql( 'o' );
	}

	/**
	 * Contacts who took a funnel offer, or who bought through the funnel and did not.
	 *
	 * @param string $filter_name One of `FUNNEL_OFFER_FIELDS`.
	 * @param array  $filter_value Unused: the funnel and step are keys of the row.
	 * @param array  $full_filter The whole row: `funnel`, `step`, `operator` and the timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_funnel_offer( $filter_name, $filter_value, $full_filter = array() ) {
		global $wpdb;

		$from        = $this->funnel_source();
		$full_filter = (array) $full_filter;
		if ( '' === $from || ! isset( self::FUNNEL_OFFER_FIELDS[ $filter_name ] ) || '' !== $this->funnel_row_problem( 'wc_funnel_offer', array(), $full_filter ) ) {
			return '';
		}

		$window = $this->purchase_window( $full_filter, 'e.created_gmt' );
		$funnel = $wpdb->prepare( ' AND e.funnel_id = %d', $full_filter['funnel'] );
		$took   = $from . $funnel . $wpdb->prepare( " AND e.type = 'accepted' AND e.kind = %s", self::FUNNEL_OFFER_FIELDS[ $filter_name ] );
		if ( ! empty( $full_filter['step'] ) ) {
			$took .= $wpdb->prepare( ' AND e.step_id = %d', $full_filter['step'] );
		}

		if ( 'yes' === $full_filter['operator'] ) {
			return "c1.email IN ( SELECT e.email {$took}{$window} )";
		}

		// "No" looks at buyers of the funnel in the range, and leaves out anyone who ever took the offer.
		return "( c1.email IN ( SELECT e.email {$from}{$funnel} AND e.type = 'purchase'{$window} ) AND c1.email NOT IN ( SELECT e.email {$took} ) )";
	}

	/**
	 * Contacts who refused a funnel offer, or who bought through the funnel and never refused it.
	 *
	 * A refusal is not an order, so `yes` does not look at order statuses.
	 *
	 * @param string $filter_name One of `FUNNEL_REJECT_FIELDS`.
	 * @param array  $filter_value Unused: the funnel and step are keys of the row.
	 * @param array  $full_filter The whole row: `funnel`, `step`, `operator` and the timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_funnel_rejected( $filter_name, $filter_value, $full_filter = array() ) {
		global $wpdb;

		$bought      = $this->funnel_source();
		$full_filter = (array) $full_filter;
		if ( '' === $bought || ! isset( self::FUNNEL_REJECT_FIELDS[ $filter_name ] ) || '' !== $this->funnel_row_problem( 'wc_funnel_rejected', array(), $full_filter ) ) {
			return '';
		}

		$window  = $this->purchase_window( $full_filter, 'e.created_gmt' );
		// No funnel picked means any funnel.
		$funnel  = empty( $full_filter['funnel'] ) ? '' : $wpdb->prepare( ' AND e.funnel_id = %d', $full_filter['funnel'] );
		$events  = $wpdb->prefix . 'mint_funnel_events';
		$refused = "FROM `{$events}` AS e WHERE e.type = 'rejected'" . $funnel . $wpdb->prepare( ' AND e.kind = %s', self::FUNNEL_REJECT_FIELDS[ $filter_name ] );
		if ( ! empty( $full_filter['step'] ) ) {
			$refused .= $wpdb->prepare( ' AND e.step_id = %d', $full_filter['step'] );
		}

		if ( 'yes' === $full_filter['operator'] ) {
			return "c1.email IN ( SELECT e.email {$refused}{$window} )";
		}

		return "( c1.email IN ( SELECT e.email {$bought}{$funnel} AND e.type = 'purchase'{$window} ) AND c1.email NOT IN ( SELECT e.email {$refused} ) )";
	}

	/**
	 * Contacts whose paid funnel orders, after refunds, pass the comparison. None counts as 0.
	 *
	 * @param string $filter_name Field name. Only `funnel_revenue` is served.
	 * @param array  $filter_value Funnel ids, or none for every funnel.
	 * @param array  $full_filter The whole row: number and timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_funnel_revenue( $filter_name, $filter_value, $full_filter = array() ) {
		$from        = $this->funnel_source();
		$full_filter = (array) $full_filter;
		$values      = array_values( array_filter( (array) $filter_value, 'strlen' ) );
		if ( '' === $from || 'funnel_revenue' !== $filter_name || '' !== $this->funnel_row_problem( 'wc_funnel_revenue', $values, $full_filter ) ) {
			return '';
		}

		$from .= " AND e.type IN ( 'purchase', 'accepted' )" . $this->purchase_window( $full_filter, 'e.created_gmt' );
		if ( $values ) {
			$from .= ' AND e.funnel_id IN ( ' . implode( ', ', array_map( 'absint', $values ) ) . ' )';
		}

		// Each order once: a bump or offer on the main order shares its id with the purchase.
		$paid    = "SELECT DISTINCT e.email, e.order_id, o.total - o.refunded_total AS paid {$from}";
		$passing = 'c1.email IN ( SELECT r.email FROM ( ' . $paid . ' ) AS r GROUP BY r.email HAVING ' . self::number_test( 'SUM( r.paid )', $full_filter, $full_filter['number_operator'] ) . ' )';

		return self::zero_passes( $full_filter ) ? "( {$passing} OR c1.email NOT IN ( SELECT e.email {$from} ) )" : $passing;
	}

	/**
	 * Contacts who bought through the picked funnels, from Pro's funnel events and the order index.
	 *
	 * Pro creates the table, fills it from past orders and says so in options. Until then, and until
	 * the order index is complete, the row cannot run.
	 *
	 * @param string $filter_name Field name. Only `funnel_purchased` is served.
	 * @param array  $filter_value Funnel ids.
	 * @param array  $full_filter The whole row: `operator` and the timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_funnel_purchased( $filter_name, $filter_value, $full_filter = array() ) {
		global $wpdb;

		$from        = $this->funnel_source();
		$values      = (array) $filter_value;
		$full_filter = (array) $full_filter;
		if ( '' === $from || 'funnel_purchased' !== $filter_name || '' !== $this->funnel_row_problem( 'wc_funnel_purchased', $values, $full_filter ) ) {
			return '';
		}

		$from = "SELECT e.email {$from} AND e.type = 'purchase'" . $this->purchase_window( $full_filter, 'e.created_gmt' );
		$tests  = array();
		foreach ( array_unique( array_map( 'absint', $values ) ) as $id ) {
			$tests[] = $wpdb->prepare( 'e.funnel_id = %d', $id );
		}

		if ( 'all' === $full_filter['operator'] ) {
			$each = array();
			foreach ( $tests as $test ) {
				$each[] = "c1.email IN ( {$from} AND {$test} )";
			}

			return implode( ' AND ', $each );
		}

		$any = implode( ' OR ', $tests );

		return 'c1.email ' . ( 'none' === $full_filter['operator'] ? 'NOT IN' : 'IN' ) . " ( {$from} AND ( {$any} ) )";
	}

	/**
	 * Whether a row that reads the order index can run. While the index is being built it says it
	 * cannot, so the membership sweep skips the segment instead of seeing everyone leave it.
	 *
	 * @param bool $filled True when the row also needs the columns the fill pass adds.
	 * @return bool
	 * @since 1.33.0
	 */
	private function order_index_ready( $filled = false ) {
		$ready = OrderIndexBuilder::is_complete() && ( ! $filled || OrderIndexBuilder::is_filled() );
		if ( ! $ready ) {
			$this->segment_row_failed = true;
		}

		return $ready;
	}

	/**
	 * Whether Creator LMS rows run: the installed Pro must say it offers them.
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	public static function lmsFiltersAvailable() {
		$pro = 'MailMintPro\\Mint\\Internal\\Admin\\Segmentation\\FilterSegmentContacts';

		return class_exists( $pro ) && method_exists( $pro, 'supports_lms_filters' ) && $pro::supports_lms_filters() && self::purchaseTimeframeAvailable();
	}

	/**
	 * What is wrong with a Creator LMS row, in words the user can act on.
	 *
	 * @param string $condition One of the `LMS_FILTERS`.
	 * @param array  $values The picked ids, as sent.
	 * @param array  $settings The row's keys.
	 * @return string The problem, or empty when the row is fine.
	 * @since 1.33.0
	 */
	private function lms_row_problem( $condition, array $values, array $settings ) {
		$labels = array(
			'wc_lms_enrolled'      => __( 'Enrolled in Course', 'mrm' ),
			'wc_lms_completed'     => __( 'Completed Course', 'mrm' ),
			'wc_lms_not_completed' => __( 'Enrolled, Not Completed', 'mrm' ),
			'wc_lms_lesson'        => __( 'Completed Lesson', 'mrm' ),
			'wc_lms_progress'      => __( 'Course Progress', 'mrm' ),
			'wc_lms_inactive'      => __( 'Enrolled but Inactive', 'mrm' ),
		);

		if ( 'wc_lms_inactive' === $condition ) {
			if ( ! isset( $settings['operator'] ) || ! in_array( $settings['operator'], array( 'any', 'none' ), true ) ) {
				return __( 'Enrolled but Inactive: pick "any of" or "none of".', 'mrm' );
			}

			// No course picked means every course.
			if ( count( $values ) > 50 || count( array_filter( $values, array( __CLASS__, 'is_id' ) ) ) !== count( $values ) ) {
				return __( 'Enrolled but Inactive: pick up to 50 courses, or none.', 'mrm' );
			}

			$days = isset( $settings['days'] ) && self::is_id( $settings['days'] ) ? (int) $settings['days'] : 0;

			return $days >= 1 && $days <= 365 ? '' : __( 'Enrolled but Inactive: enter a whole number of days from 1 to 365.', 'mrm' );
		}

		if ( 'wc_lms_progress' === $condition ) {
			if ( ! self::is_id( isset( $settings['course'] ) ? $settings['course'] : '' ) ) {
				return __( 'Course Progress: pick a course.', 'mrm' );
			}

			$operator = isset( $settings['number_operator'] ) ? $settings['number_operator'] : '';
			if ( ! in_array( $operator, self::NUMBER_OPERATORS, true ) ) {
				return __( 'Course Progress: pick how to compare the number.', 'mrm' );
			}

			$number = self::lms_percent( isset( $settings['number'] ) ? $settings['number'] : null );
			$end    = 'between_numbers' === $operator ? self::lms_percent( isset( $settings['number_end'] ) ? $settings['number_end'] : null ) : 0;
			if ( null === $number || null === $end ) {
				return __( 'Course Progress: enter a whole number from 0 to 100.', 'mrm' );
			}

			return 'between_numbers' === $operator && $end < $number ? __( 'Course Progress: the second number cannot be smaller than the first.', 'mrm' ) : '';
		}

		if ( 'wc_lms_lesson' === $condition ) {
			if ( ! self::is_id( isset( $settings['course'] ) ? $settings['course'] : '' ) ) {
				return __( 'Completed Lesson: pick a course.', 'mrm' );
			}

			return $this->purchase_row_problem(
				$values,
				$settings,
				array(
					'label' => $labels[ $condition ],
					'one'   => __( 'lesson, quiz or assignment', 'mrm' ),
					'many'  => __( 'lessons, quizzes or assignments', 'mrm' ),
				)
			);
		}

		return $this->purchase_row_problem(
			$values,
			$settings,
			array(
				'label' => $labels[ $condition ],
				'one'   => __( 'course', 'mrm' ),
				'many'  => __( 'courses', 'mrm' ),
			)
		);
	}

	/**
	 * Whether every table another plugin owns is there, with the columns a row reads (spec 0019, AC-5).
	 * One `SHOW COLUMNS` per table for the whole process. It checks names only, not types or values.
	 *
	 * @param array $needs Table name without the prefix => the column names the row reads.
	 * @return bool
	 * @since 1.33.0
	 */
	public static function pluginTablesReady( array $needs ) {
		global $wpdb;

		foreach ( $needs as $name => $columns ) {
			$table = $wpdb->prefix . $name;
			if ( ! isset( self::$plugin_tables[ $table ] ) ) {
				$quiet = $wpdb->suppress_errors( true );
				$found = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) );
				$wpdb->suppress_errors( $quiet );

				self::$plugin_tables[ $table ] = is_array( $found ) ? $found : array();
			}

			if ( array_diff( (array) $columns, self::$plugin_tables[ $table ] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Forget the tables and columns seen so far, for a request that creates or drops them (an install, a test).
	 *
	 * @return void
	 * @since 1.33.0
	 */
	public static function forgetPluginTables() {
		self::$plugin_tables = array();
	}

	/**
	 * Whether a row for another plugin can run: the plugin is active and its tables and columns are
	 * there. A row that cannot sets the failed flag, so it matches nobody and the sweep skips the
	 * segment, and it records the plugin's name for the preview.
	 *
	 * @param string $plugin The plugin's name, as the owner knows it.
	 * @param bool   $active Whether the plugin is active and Pro offers its rows.
	 * @param array  $needs Table name without the prefix => the column names the row reads.
	 * @return bool
	 * @since 1.33.0
	 */
	private function pluginReady( $plugin, $active, array $needs ) {
		$ready = $active && self::pluginTablesReady( $needs );
		if ( ! $ready ) {
			$this->segment_row_failed                = true;
			$this->unreadable_plugins[ $plugin ] = $plugin;
		}

		return $ready;
	}

	/**
	 * The refusal for a save that still holds a row of a plugin that is switched off (spec 0019, AC-2).
	 * Removing the row, or switching the plugin on, lets the save through.
	 *
	 * @param string $plugin The plugin's name, as the owner knows it.
	 * @param string $constant A constant the plugin defines while it is active.
	 * @return \WP_Error|null The refusal, or null when the plugin is active.
	 * @since 1.33.0
	 */
	private function pluginOffError( $plugin, $constant ) {
		if ( defined( $constant ) ) {
			return null;
		}

		return new \WP_Error(
			'mint_segment_plugin_off',
			/* translators: %s: the plugin's name. */
			sprintf( __( '%1$s is switched off, so a segment with its conditions cannot be saved. Switch %1$s on, or remove those conditions.', 'mrm' ), $plugin ),
			array( 'status' => 422 )
		);
	}

	/**
	 * The plugins whose rows could not be read in the definitions built so far.
	 *
	 * @return string[]
	 * @since 1.33.0
	 */
	public function unreadablePlugins() {
		return array_values( $this->unreadable_plugins );
	}

	/**
	 * Whether a Creator LMS table exists, asked once per request.
	 *
	 * @param string $name The table name without the prefix, such as `crlms_user_enrollment`.
	 * @return bool
	 * @since 1.33.0
	 */
	private static function lms_table_exists( $name ) {
		global $wpdb;

		$table = $wpdb->prefix . $name;
		if ( ! isset( self::$lms_tables[ $table ] ) ) {
			self::$lms_tables[ $table ] = $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		}

		return self::$lms_tables[ $table ];
	}

	/**
	 * Forget which Creator LMS tables exist, for a request that creates or drops them (an install, a test).
	 *
	 * @return void
	 * @since 1.33.0
	 */
	public static function forgetLmsTables() {
		self::$lms_tables = array();
	}

	/**
	 * Whether a Creator LMS row can run: Pro offers it and every table it reads exists. A row that
	 * cannot says so, and the membership sweep then skips its segment.
	 *
	 * @param string[] $tables Tables the row reads, without the prefix.
	 * @return bool
	 * @since 1.33.0
	 */
	private function lms_ready( array $tables ) {
		$ready = self::lmsFiltersAvailable();
		foreach ( $tables as $table ) {
			$ready = $ready && self::lms_table_exists( $table );
		}

		if ( ! $ready ) {
			$this->segment_row_failed = true;
		}

		return $ready;
	}

	/**
	 * A student's email as the contacts table writes it. The two tables may use different collations,
	 * so the student side is brought to the contact side's (spec 0010, AC-2).
	 *
	 * @param string $alias The users table alias in the query.
	 * @return string SQL for the select list, named `email`.
	 * @since 1.33.0
	 */
	private static function lms_email( $alias = 'u' ) {
		global $wpdb;
		static $collation = null;

		if ( null === $collation ) {
			$column    = $wpdb->get_row( $wpdb->prepare( 'SHOW FULL COLUMNS FROM %i LIKE %s', $wpdb->prefix . 'mint_contacts', 'email' ) );
			$collation = $column && ! empty( $column->Collation ) && preg_match( '/^[a-z0-9_]+$/i', $column->Collation ) ? $column->Collation : '';
		}

		return "{$alias}.user_email" . ( '' === $collation ? '' : " COLLATE {$collation}" ) . ' AS email';
	}

	/**
	 * The emails of students with an enrollment in one course that passes a test, as one query.
	 *
	 * Enrollment dates are in site time, and a zero date is never inside a time range.
	 *
	 * @param int    $course Course id.
	 * @param string $test Prepared tests on the enrollment alias `e`, such as `e.status = 'enrolled'`.
	 * @param string $window Prepared time range, or empty.
	 * @param string $column The date column the range is on, `e.start_date` or `e.end_date`.
	 * @return string SQL that selects one `email` column.
	 * @since 1.33.0
	 */
	private function lms_enrollment_emails( $course, $test, $window, $column ) {
		global $wpdb;

		$enrollments = $wpdb->prefix . 'crlms_user_enrollment';
		$range       = '' === $window ? '' : " AND {$column} >= '1000-01-01 00:00:00'" . $window;

		return 'SELECT ' . self::lms_email() . " FROM `{$enrollments}` AS e INNER JOIN `{$wpdb->users}` AS u ON u.ID = e.user_id WHERE " . $wpdb->prepare( 'e.course_id = %d', $course ) . " AND {$test}{$range}";
	}

	/**
	 * Contacts by the state of their enrollment in the picked courses (spec 0010, AC-5 to AC-7).
	 *
	 * Only an `enrolled` row counts. The completed mark is Creator LMS's own stored `progress` flag.
	 *
	 * @param string $condition One of the `LMS_FILTERS` that reads enrollments.
	 * @param string $filter_name The row's field.
	 * @param array  $filter_value Course ids.
	 * @param array  $full_filter The whole row: `operator` and the timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function lms_enrollment_match( $condition, $filter_name, $filter_value, $full_filter ) {
		// The test on the enrollment, and the date the time range is on.
		$kinds = array(
			'wc_lms_enrolled'      => array( "e.status = 'enrolled'", 'e.start_date' ),
			'wc_lms_completed'     => array( "e.status = 'enrolled' AND e.progress = 'completed'", 'e.end_date' ),
			'wc_lms_not_completed' => array( "e.status = 'enrolled' AND e.progress = 'running'", 'e.start_date' ),
		);

		$values      = (array) $filter_value;
		$full_filter = (array) $full_filter;
		if ( ! $this->lms_ready( array( 'crlms_user_enrollment' ) ) || self::LMS_FILTERS[ $condition ] !== $filter_name || '' !== $this->lms_row_problem( $condition, $values, $full_filter ) ) {
			return '';
		}

		$window = $this->purchase_window( $full_filter, $kinds[ $condition ][1], true );
		$list   = array();
		foreach ( array_unique( array_map( 'absint', $values ) ) as $course ) {
			$list[] = $this->lms_enrollment_emails( $course, $kinds[ $condition ][0], $window, $kinds[ $condition ][1] );
		}

		return self::email_lists_match( $list, $full_filter['operator'], false );
	}

	/**
	 * Contacts by the courses they are enrolled in. The time range is on the enrollment start date.
	 *
	 * @param string $filter_name Field name. Only `lms_enrolled` is served.
	 * @param array  $filter_value Course ids.
	 * @param array  $full_filter The whole row: `operator` and the timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_lms_enrolled( $filter_name, $filter_value, $full_filter = array() ) {
		return $this->lms_enrollment_match( 'wc_lms_enrolled', $filter_name, $filter_value, $full_filter );
	}

	/**
	 * Contacts who completed the picked courses. The time range is on the completion date.
	 *
	 * @param string $filter_name Field name. Only `lms_completed` is served.
	 * @param array  $filter_value Course ids.
	 * @param array  $full_filter The whole row: `operator` and the timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_lms_completed( $filter_name, $filter_value, $full_filter = array() ) {
		return $this->lms_enrollment_match( 'wc_lms_completed', $filter_name, $filter_value, $full_filter );
	}

	/**
	 * Contacts enrolled in the picked courses and not finished. The time range is on the enrollment start date.
	 *
	 * @param string $filter_name Field name. Only `lms_not_completed` is served.
	 * @param array  $filter_value Course ids.
	 * @param array  $full_filter The whole row: `operator` and the timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_lms_not_completed( $filter_name, $filter_value, $full_filter = array() ) {
		return $this->lms_enrollment_match( 'wc_lms_not_completed', $filter_name, $filter_value, $full_filter );
	}

	/**
	 * Contacts who finished the picked lessons, quizzes or assignments of one course. The time range
	 * is on the day each was finished. A finished item is history, so it counts whatever the enrollment's status is now.
	 *
	 * @param string $filter_name Field name. Only `lms_lesson` is served.
	 * @param array  $filter_value Item ids.
	 * @param array  $full_filter The whole row: `course`, `operator` and the timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_lms_lesson( $filter_name, $filter_value, $full_filter = array() ) {
		global $wpdb;

		$values      = (array) $filter_value;
		$full_filter = (array) $full_filter;
		if ( ! $this->lms_ready( array( 'crlms_user_enrollment', 'crlms_user_progress' ) ) || 'lms_lesson' !== $filter_name || '' !== $this->lms_row_problem( 'wc_lms_lesson', $values, $full_filter ) ) {
			return '';
		}

		$window = $this->purchase_window( $full_filter, 'up.start_date', true );
		$range  = '' === $window ? '' : " AND up.start_date >= '1000-01-01 00:00:00'" . $window;
		$list   = array();
		foreach ( array_unique( array_map( 'absint', $values ) ) as $item ) {
			$list[] = 'SELECT ' . self::lms_email() . " FROM `{$wpdb->prefix}crlms_user_enrollment` AS e INNER JOIN `{$wpdb->users}` AS u ON u.ID = e.user_id INNER JOIN `{$wpdb->prefix}crlms_user_progress` AS up ON up.enrollment_id = e.id AND up.status = 'completed' WHERE " . $wpdb->prepare( 'e.course_id = %d AND up.content_id = %d', $full_filter['course'], $item ) . $range;
		}

		return self::email_lists_match( $list, $full_filter['operator'], false );
	}

	/**
	 * A percent from a row, or null when it is not a whole number from 0 to 100.
	 *
	 * @param mixed $raw The number as sent.
	 * @return int|null
	 * @since 1.33.0
	 */
	private static function lms_percent( $raw ) {
		$raw = is_scalar( $raw ) ? trim( (string) $raw ) : '';

		return preg_match( '/^\d{1,3}$/', $raw ) && (int) $raw <= 100 ? (int) $raw : null;
	}

	/**
	 * The progress Creator LMS shows for a student who finished some of a course's items
	 * (`StudentStore::get_over_all_completion_rate`): the share rounded half up, and 99 until every item is done.
	 *
	 * @param int $finished Items finished.
	 * @param int $total Items the course holds now.
	 * @return int 0 to 100.
	 * @since 1.33.0
	 */
	private static function lms_progress_of( $finished, $total ) {
		if ( $total < 1 ) {
			return 0;
		}

		$rate = min( 100, (int) number_format( ( $finished / $total ) * 100, 0, '.', '' ) );

		return $finished < $total && 100 === $rate ? 99 : $rate;
	}

	/**
	 * Whether a progress passes the row's comparison.
	 *
	 * @param int   $progress 0 to 100.
	 * @param array $row The row, already checked.
	 * @return bool
	 * @since 1.33.0
	 */
	private static function lms_progress_passes( $progress, array $row ) {
		$number = (int) $row['number'];
		$end    = isset( $row['number_end'] ) ? (int) $row['number_end'] : 0;

		switch ( $row['number_operator'] ) {
			case 'greater_than':
				return $progress > $number;
			case 'less_than':
				return $progress < $number;
			case 'equal':
				return $progress === $number;
			case 'does_not_equal':
				return $progress !== $number;
			case 'at_least':
				return $progress >= $number;
			case 'at_most':
				return $progress <= $number;
			default:
				return $progress >= $number && $progress <= $end;
		}
	}

	/**
	 * Contacts by how far through a course they are.
	 *
	 * Only enrolled students count. Progress is read the way Creator LMS does: the items a student
	 * finished across all their rows for the course, over the published items the course holds now.
	 * A course with no items is 0 and a completed enrollment is 100. Progress only rises with the
	 * items finished, so the comparison becomes ranges of that count, worked out here in PHP.
	 *
	 * @param string $filter_name Field name. Only `lms_progress` is served.
	 * @param array  $filter_value Unused: the course is a key of the row.
	 * @param array  $full_filter The whole row: `course`, `number_operator`, `number` and `number_end`.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_lms_progress( $filter_name, $filter_value, $full_filter = array() ) {
		global $wpdb;

		$full_filter = (array) $full_filter;
		if ( ! $this->lms_ready( array( 'crlms_user_enrollment', 'crlms_user_progress', 'crlms_chapter_relationship', 'crlms_content_relationship' ) ) || 'lms_progress' !== $filter_name || '' !== $this->lms_row_problem( 'wc_lms_progress', array(), $full_filter ) ) {
			return '';
		}

		$course = (int) $full_filter['course'];
		$types  = "'text', 'video', 'audio', 'session', 'quiz', 'assignment'";
		$enroll = $wpdb->prefix . 'crlms_user_enrollment';
		$chap   = $wpdb->prefix . 'crlms_chapter_relationship';
		$cont   = $wpdb->prefix . 'crlms_content_relationship';
		// The items the course holds now, in the way Creator LMS counts them (one row per item and chapter).
		$rows  = $wpdb->get_col( $wpdb->prepare( "SELECT lr.content_id FROM `{$chap}` AS cr INNER JOIN `{$cont}` AS lr ON lr.chapter_id = cr.chapter_id INNER JOIN {$wpdb->posts} AS p ON p.ID = lr.content_id WHERE cr.course_id = %d AND lr.content_type IN ( {$types} ) AND p.post_status = 'publish'", $course ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$total = count( $rows );
		// shortcut: the ids go into the query as a list, fine for any real course; upgrade to a join if a course holds tens of thousands of items.
		$items = implode( ', ', array_map( 'absint', array_unique( $rows ) ) ) ?: '0';

		// A completed enrollment is 100, unless the course holds nothing.
		$done_ok = $total > 0 && self::lms_progress_passes( 100, $full_filter );
		$ranges  = array();
		for ( $finished = 0; $finished <= $total; $finished++ ) {
			if ( ! self::lms_progress_passes( self::lms_progress_of( $finished, $total ), $full_filter ) ) {
				continue;
			}
			$last = count( $ranges ) - 1;
			if ( $last >= 0 && $ranges[ $last ][1] === $finished - 1 ) {
				$ranges[ $last ][1] = $finished;
			} else {
				$ranges[] = array( $finished, $finished );
			}
		}

		$tests = array();
		foreach ( $ranges as $range ) {
			// The top range has no upper end: a count past the total cannot happen, and must not fall out.
			$tests[] = $range[1] === $total ? $wpdb->prepare( 'COALESCE( f.finished, 0 ) >= %d', $range[0] ) : $wpdb->prepare( 'COALESCE( f.finished, 0 ) BETWEEN %d AND %d', $range[0], $range[1] );
		}
		$matches = array();
		if ( $done_ok ) {
			$matches[] = 's.done = 1';
		}
		if ( $tests ) {
			$matches[] = 's.done = 0 AND ( ' . implode( ' OR ', $tests ) . ' )';
		}
		if ( ! $matches ) {
			return '';
		}

		$enrolled = $wpdb->prepare( "SELECT e.user_id, MAX( e.status = 'enrolled' AND e.progress = 'completed' ) AS done FROM `{$enroll}` AS e WHERE e.course_id = %d GROUP BY e.user_id HAVING MAX( e.status = 'enrolled' ) = 1", $course ); // phpcs:ignore WordPress.DB.PreparedSQL
		$counted  = $wpdb->prepare( "SELECT e.user_id, COUNT( DISTINCT up.content_id ) AS finished FROM `{$enroll}` AS e INNER JOIN `{$wpdb->prefix}crlms_user_progress` AS up ON up.enrollment_id = e.id AND up.status = 'completed' WHERE e.course_id = %d AND up.content_id IN ( {$items} ) GROUP BY e.user_id", $course ); // phpcs:ignore WordPress.DB.PreparedSQL

		return 'c1.email IN ( SELECT ' . self::lms_email() . " FROM ( {$enrolled} ) AS s INNER JOIN `{$wpdb->users}` AS u ON u.ID = s.user_id LEFT JOIN ( {$counted} ) AS f ON f.user_id = s.user_id WHERE ( " . implode( ' ) OR ( ', $matches ) . ' ) )';
	}

	/**
	 * Contacts by the day of their newest learning activity: a finished item, or a saved video position,
	 * in any course and whatever the enrollment's status. A student with no activity is not included.
	 *
	 * Dates are whole days in site time. A video position is saved by MySQL's own clock, so on a site whose
	 * database time zone differs from the site's, a calendar day test on it can be off by that gap.
	 *
	 * @param string $kind `before`, `after`, `on` or `between`.
	 * @param string $first A `Y-m-d` day.
	 * @param string $last The last day, for `between`.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function lms_last_activity( $kind, $first, $last = '' ) {
		global $wpdb;

		if ( ! $this->lms_ready( array( 'crlms_user_enrollment', 'crlms_user_progress' ) ) ) {
			return '';
		}

		$start = $this->purchase_day( $first, '00:00:00', true );
		$end   = $this->purchase_day( 'between' === $kind ? $last : $first, '23:59:59', true );
		if ( '' === $start || '' === $end || ( 'between' === $kind && $end < $start ) ) {
			return '';
		}

		$tests = array(
			'before'  => $wpdb->prepare( 'm.at < %s', $start ),
			'after'   => $wpdb->prepare( 'm.at > %s', $end ),
			'on'      => $wpdb->prepare( 'm.at BETWEEN %s AND %s', $start, $end ),
			'between' => $wpdb->prepare( 'm.at BETWEEN %s AND %s', $start, $end ),
		);

		return 'c1.email IN ( ' . $this->lms_activity_emails( $tests[ $kind ] ) . ' )';
	}

	/**
	 * Students with their newest activity, kept when a test on it passes.
	 *
	 * The newest time is found per user id first, on numbers, and only then joined to the users table.
	 * The student's email is brought to the contact side's collation in the outer select: MySQL 8.4
	 * drops the test of a wrapped subquery otherwise.
	 *
	 * @param string $test The test on `m.at`, prepared.
	 * @return string SQL that selects one `email` column.
	 * @since 1.33.0
	 */
	private function lms_activity_emails( $test ) {
		global $wpdb;

		$progress = "SELECT e.user_id, up.start_date AS at FROM `{$wpdb->prefix}crlms_user_enrollment` AS e INNER JOIN `{$wpdb->prefix}crlms_user_progress` AS up ON up.enrollment_id = e.id AND up.status = 'completed' AND up.start_date >= '1000-01-01 00:00:00'";
		// Video watching has its own table; without it, only finished items count.
		$video = self::lms_table_exists( 'crlms_video_progress' ) ? " UNION ALL SELECT v.user_id, v.last_updated FROM `{$wpdb->prefix}crlms_video_progress` AS v" : '';

		return 'SELECT ' . self::lms_email() . " FROM ( SELECT a.user_id, MAX( a.at ) AS at FROM ( {$progress}{$video} ) AS a GROUP BY a.user_id ) AS m INNER JOIN `{$wpdb->users}` AS u ON u.ID = m.user_id WHERE {$test}";
	}

	/**
	 * Contacts enrolled in a course, not finished, who began it at least N days ago and have done
	 * nothing in it since: no finished item and no saved video position.
	 *
	 * N counts calendar days back from the start of today in site time.
	 *
	 * @param string $filter_name Field name. Only `lms_inactive` is served.
	 * @param array  $filter_value Course ids, or none for every course.
	 * @param array  $full_filter The whole row: `operator` (`any` or `none`) and `days`.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_lms_inactive( $filter_name, $filter_value, $full_filter = array() ) {
		global $wpdb;

		$values      = array_unique( array_map( 'absint', (array) $filter_value ) );
		$full_filter = (array) $full_filter;
		if ( ! $this->lms_ready( array( 'crlms_user_enrollment', 'crlms_user_progress' ) ) || 'lms_inactive' !== $filter_name || '' !== $this->lms_row_problem( 'wc_lms_inactive', (array) $filter_value, $full_filter ) ) {
			return '';
		}

		$cutoff  = ( new \DateTime( 'today', wp_timezone() ) )->modify( '-' . (int) $full_filter['days'] . ' days' )->format( 'Y-m-d H:i:s' );
		$e       = "`{$wpdb->prefix}crlms_user_enrollment`";
		$courses = $values ? ' AND %s.course_id IN ( ' . implode( ', ', $values ) . ' )' : '';
		// Who did something since the cutoff, once per course, then left out with an anti join.
		$active = "LEFT JOIN ( SELECT DISTINCT e3.user_id, e3.course_id FROM {$e} AS e3 INNER JOIN `{$wpdb->prefix}crlms_user_progress` AS up ON up.enrollment_id = e3.id AND up.status = 'completed' AND " . $wpdb->prepare( 'up.start_date >= %s', $cutoff ) . sprintf( $courses, 'e3' ) . ' ) AS act ON act.user_id = e.user_id AND act.course_id = e.course_id';
		$none   = 'act.user_id IS NULL';
		if ( self::lms_table_exists( 'crlms_video_progress' ) ) {
			$active .= " LEFT JOIN ( SELECT DISTINCT v.user_id, v.course_id FROM `{$wpdb->prefix}crlms_video_progress` AS v WHERE " . $wpdb->prepare( 'v.last_updated >= %s', $cutoff ) . sprintf( $courses, 'v' ) . ' ) AS vid ON vid.user_id = e.user_id AND vid.course_id = e.course_id';
			$none  .= ' AND vid.user_id IS NULL';
		}
		$list = 'SELECT ' . self::lms_email() . " FROM {$e} AS e INNER JOIN `{$wpdb->users}` AS u ON u.ID = e.user_id {$active} WHERE e.status = 'enrolled' AND e.progress = 'running'"
			. sprintf( $courses, 'e' )
			. " AND e.start_date >= '1000-01-01 00:00:00' AND " . $wpdb->prepare( 'e.start_date <= %s', $cutoff )
			. " AND {$none}";

		return self::email_lists_match( array( $list ), $full_filter['operator'], false );
	}

	/**
	 * Whether automation activity rows run: the installed Pro must say it offers them.
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	public static function automationFiltersAvailable() {
		$pro = 'MailMintPro\\Mint\\Internal\\Admin\\Segmentation\\FilterSegmentContacts';

		return class_exists( $pro ) && method_exists( $pro, 'supports_automation_filters' ) && $pro::supports_automation_filters() && self::purchaseTimeframeAvailable();
	}

	/**
	 * What is wrong with an automation row, in words the user can act on.
	 *
	 * @param string $condition One of the `AUTOMATION_FILTERS`.
	 * @param array  $values Picked automation ids.
	 * @param array  $settings The row's `operator` and timeframe keys.
	 * @return string The problem, or empty when the row is fine.
	 * @since 1.33.0
	 */
	private function automation_row_problem( $condition, array $values, array $settings ) {
		$labels = array(
			'wc_automation_entered'   => __( 'Entered Automation', 'mrm' ),
			'wc_automation_in'        => __( 'Currently In Automation', 'mrm' ),
			'wc_automation_completed' => __( 'Completed Automation', 'mrm' ),
		);

		return $this->purchase_row_problem(
			$values,
			$settings,
			array(
				'label' => $labels[ $condition ],
				'one'   => __( 'automation', 'mrm' ),
				'many'  => __( 'automations', 'mrm' ),
			)
		);
	}

	/**
	 * Contacts by their runs of the picked automations (spec 0011, AC-5 to AC-8).
	 *
	 * @param string $condition One of the `AUTOMATION_FILTERS`.
	 * @param string $filter_name The row's field.
	 * @param array  $filter_value Automation ids.
	 * @param array  $full_filter The whole row: `operator` and the timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function automation_match( $condition, $filter_name, $filter_value, $full_filter ) {
		global $wpdb;

		$values      = (array) $filter_value;
		$full_filter = (array) $full_filter;
		// Past runs are read from the log first: until then an exclusion would let people through.
		$fill = get_option( 'mint_automation_runs_fill' );
		if ( ! self::automationFiltersAvailable() || empty( $fill['status'] ) || 'done' !== $fill['status'] || ! \MintMail\App\Internal\Automation\AutomationRuns::exists() ) {
			$this->segment_row_failed = true;

			return '';
		}
		if ( self::AUTOMATION_FILTERS[ $condition ] !== $filter_name || '' !== $this->automation_row_problem( $condition, $values, $full_filter ) ) {
			return '';
		}

		// The test on the run, and the date the time range is on. "Currently in" has no time range.
		$kinds = array(
			'wc_automation_entered'   => array( '', 'r.entered_at' ),
			'wc_automation_in'        => array( " AND r.status = 'active'", '' ),
			'wc_automation_completed' => array( " AND r.status = 'completed'", 'r.ended_at' ),
		);
		list( $status, $column ) = $kinds[ $condition ];
		$window                  = '' === $column ? '' : $this->purchase_window( $full_filter, $column, true );
		$runs                    = \MintMail\App\Internal\Automation\AutomationRuns::table();
		$list                    = array();
		foreach ( array_unique( array_map( 'absint', $values ) ) as $id ) {
			$list[] = "SELECT r.email FROM `{$runs}` AS r WHERE " . $wpdb->prepare( 'r.automation_id = %d', $id ) . $status . $window;
		}

		return self::email_lists_match( $list, $full_filter['operator'], false );
	}

	/**
	 * Contacts who entered the picked automations. The time range is on the entry.
	 *
	 * @param string $filter_name Field name. Only `automation_entered` is served.
	 * @param array  $filter_value Automation ids.
	 * @param array  $full_filter The whole row.
	 * @return string
	 * @since 1.33.0
	 */
	private function wc_automation_entered( $filter_name, $filter_value, $full_filter = array() ) {
		return $this->automation_match( 'wc_automation_entered', $filter_name, $filter_value, $full_filter );
	}

	/**
	 * Contacts inside the picked automations now.
	 *
	 * @param string $filter_name Field name. Only `automation_in` is served.
	 * @param array  $filter_value Automation ids.
	 * @param array  $full_filter The whole row.
	 * @return string
	 * @since 1.33.0
	 */
	private function wc_automation_in( $filter_name, $filter_value, $full_filter = array() ) {
		return $this->automation_match( 'wc_automation_in', $filter_name, $filter_value, $full_filter );
	}

	/**
	 * Contacts who completed the picked automations. The time range is on the day the run ended.
	 *
	 * @param string $filter_name Field name. Only `automation_completed` is served.
	 * @param array  $filter_value Automation ids.
	 * @param array  $full_filter The whole row.
	 * @return string
	 * @since 1.33.0
	 */
	private function wc_automation_completed( $filter_name, $filter_value, $full_filter = array() ) {
		return $this->automation_match( 'wc_automation_completed', $filter_name, $filter_value, $full_filter );
	}

	/**
	 * Whether RFM rows run: WooCommerce is on and the installed Pro says it offers them.
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	public static function rfmFiltersAvailable() {
		$pro = 'MailMintPro\\Mint\\Internal\\Admin\\Segmentation\\FilterSegmentContacts';

		return MrmCommon::is_wc_active() && class_exists( $pro ) && method_exists( $pro, 'supports_rfm_filters' ) && $pro::supports_rfm_filters();
	}

	/**
	 * The RFM group names, in the order they are offered.
	 *
	 * @return string[] Key => label.
	 * @since 1.33.0
	 */
	public static function rfmGroupLabels() {
		return array(
			'champions'           => __( 'Champions', 'mrm' ),
			'loyal'               => __( 'Loyal', 'mrm' ),
			'potential_loyalists' => __( 'Potential loyalists', 'mrm' ),
			'new'                 => __( 'New', 'mrm' ),
			'need_attention'      => __( 'Need attention', 'mrm' ),
			'at_risk'             => __( 'At risk', 'mrm' ),
			'cannot_lose'         => __( 'Cannot lose them', 'mrm' ),
			'lost'                => __( 'Lost', 'mrm' ),
		);
	}

	/**
	 * What is wrong with an RFM group row, in words the user can act on.
	 *
	 * @param array $values The picked group keys.
	 * @param array $settings The row's keys.
	 * @return string The problem, or empty when the row is fine.
	 * @since 1.33.0
	 */
	private static function rfm_row_problem( array $values, array $settings ) {
		if ( ! isset( $settings['operator'] ) || ! in_array( $settings['operator'], array( 'any', 'none' ), true ) ) {
			return __( 'RFM Group: pick a match type (any of or none of).', 'mrm' );
		}

		foreach ( $values as $value ) {
			if ( ! is_string( $value ) || ! in_array( $value, self::RFM_GROUPS, true ) ) {
				return __( 'RFM Group: one of the picked groups is not valid.', 'mrm' );
			}
		}

		return $values ? '' : __( 'RFM Group: pick at least one group.', 'mrm' );
	}

	/**
	 * What is wrong with an RFM score row, in words the user can act on.
	 *
	 * @param array $settings The row's keys: `number_operator`, `number` and `number_end`.
	 * @return string The problem, or empty when the row is fine.
	 * @since 1.33.0
	 */
	private static function rfm_score_problem( array $settings ) {
		$operator = isset( $settings['number_operator'] ) ? $settings['number_operator'] : '';
		if ( ! in_array( $operator, self::NUMBER_OPERATORS, true ) ) {
			return __( 'RFM score: pick how to compare the number.', 'mrm' );
		}

		$numbers = array( isset( $settings['number'] ) ? $settings['number'] : null );
		if ( 'between_numbers' === $operator ) {
			$numbers[] = isset( $settings['number_end'] ) ? $settings['number_end'] : null;
		}
		foreach ( $numbers as $number ) {
			if ( ! is_scalar( $number ) || ! preg_match( '/^[1-5]$/', trim( (string) $number ) ) ) {
				return __( 'Enter a score from 1 to 5.', 'mrm' );
			}
		}

		if ( 'between_numbers' === $operator && (int) $numbers[1] < (int) $numbers[0] ) {
			return __( 'RFM score: the second number cannot be smaller than the first.', 'mrm' );
		}

		return '';
	}

	/**
	 * Contacts whose recency, frequency or money score passes the comparison. Only scored contacts.
	 *
	 * @param string $filter_name One of the `RFM_SCORES`.
	 * @param array  $filter_value Not read: the number sits in the row's keys.
	 * @param array  $full_filter The whole row: `number_operator`, `number` and `number_end`.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_rfm_score( $filter_name, $filter_value, $full_filter = array() ) {
		global $wpdb;

		$full_filter = (array) $full_filter;
		if ( ! isset( self::RFM_SCORES[ $filter_name ] ) || ! self::rfmFiltersAvailable() || '' !== self::rfm_score_problem( $full_filter ) || ! $this->rfm_scored() ) {
			return '';
		}

		$scores = $wpdb->prefix . RfmScoresSchema::$table_name;
		$test   = self::number_test( 'rfm.' . self::RFM_SCORES[ $filter_name ], $full_filter, $full_filter['number_operator'] );

		return "c1.email IN ( SELECT rfm.email_address FROM {$scores} AS rfm WHERE {$test} )";
	}

	/**
	 * Whether a scoring run has succeeded. Before the first one nothing is known, so the segment fails:
	 * otherwise "none of" would reach everyone.
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	private function rfm_scored() {
		if ( get_option( RfmScorer::LAST_RUN ) ) {
			return true;
		}
		$this->segment_row_failed = true;

		return false;
	}

	/**
	 * Contacts in (or not in) the picked RFM groups. A contact with no score is in none of them.
	 *
	 * @param string $filter_name Field name. Only `rfm_group` is served.
	 * @param array  $filter_value Group keys.
	 * @param array  $full_filter The whole row: `operator`.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_rfm_group( $filter_name, $filter_value, $full_filter = array() ) {
		global $wpdb;

		$values = (array) $filter_value;
		if ( 'rfm_group' !== $filter_name || ! self::rfmFiltersAvailable() || '' !== self::rfm_row_problem( $values, (array) $full_filter ) ) {
			return '';
		}

		if ( ! $this->rfm_scored() ) {
			return '';
		}

		$scores = $wpdb->prefix . RfmScoresSchema::$table_name;
		$in     = implode( ', ', array_fill( 0, count( $values ), '%s' ) );
		$list   = $wpdb->prepare( "SELECT rfm.email_address FROM {$scores} AS rfm WHERE rfm.rfm_group IN ( {$in} )", array_values( $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders

		return ( 'none' === $full_filter['operator'] ? 'c1.email NOT IN ( ' : 'c1.email IN ( ' ) . $list . ' )';
	}

	/**
	 * Whether Mail Mint form rows run: the installed Pro says it offers them. No other plugin is needed.
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	public static function formFiltersAvailable() {
		$pro = 'MailMintPro\\Mint\\Internal\\Admin\\Segmentation\\FilterSegmentContacts';

		return class_exists( $pro ) && method_exists( $pro, 'supports_form_filters' ) && $pro::supports_form_filters() && self::purchaseTimeframeAvailable();
	}

	/**
	 * The words a form row's problems are written in.
	 *
	 * @return string[]
	 * @since 1.33.0
	 */
	private static function form_words() {
		return array(
			'label' => __( 'Submitted a Form', 'mrm' ),
			'one'   => __( 'form', 'mrm' ),
			'many'  => __( 'forms', 'mrm' ),
		);
	}

	/**
	 * The submission date as a site time column. The table stores it in the database's own time zone
	 * (it is `DEFAULT CURRENT_TIMESTAMP`), so it is moved by the difference between the database clock
	 * and the site clock, rounded to a quarter of an hour. A clock change can be up to an hour off.
	 *
	 * @param string $alias The submissions table alias.
	 * @return string SQL for a column, never user input.
	 * @since 1.33.0
	 */
	private function form_time_column( $alias ) {
		global $wpdb;

		$database = strtotime( (string) $wpdb->get_var( 'SELECT NOW()' ) );
		$offset   = (int) ( round( ( strtotime( current_time( 'mysql' ) ) - $database ) / 900 ) * 900 );

		return 0 === $offset ? "{$alias}.created_at" : "DATE_ADD( {$alias}.created_at, INTERVAL {$offset} SECOND )";
	}

	/**
	 * Contacts who submitted (or did not submit) the picked Mail Mint forms. A trashed submission never
	 * counts. "None of" is written with NOT EXISTS, so a submission with no contact cannot empty it.
	 *
	 * @param string $filter_name Field name. Only `form_submitted` is served.
	 * @param array  $filter_value Form ids.
	 * @param array  $full_filter The whole row: `operator` and the time range.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_form_submitted( $filter_name, $filter_value, $full_filter = array() ) {
		global $wpdb;

		$values      = (array) $filter_value;
		$full_filter = (array) $full_filter;
		if ( ! $this->pluginReady( 'Mail Mint forms', self::formFiltersAvailable(), array() ) || 'form_submitted' !== $filter_name || '' !== $this->purchase_row_problem( $values, $full_filter, self::form_words() ) ) {
			return '';
		}

		$window = $this->purchase_window( $full_filter, $this->form_time_column( 's' ), true );
		$table  = $wpdb->prefix . FormSubmissionsSchema::$table_name;
		$ids    = array_values( array_unique( array_filter( array_map( 'absint', $values ) ) ) );
		$some   = function ( array $forms ) use ( $wpdb, $table, $window ) {
			$in = implode( ', ', array_fill( 0, count( $forms ), '%d' ) );

			return $wpdb->prepare( "EXISTS ( SELECT 1 FROM {$table} AS s WHERE s.contact_id = c1.id AND s.status <> 'trashed' AND s.form_id IN ( {$in} ){$window} )", $forms ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
		};

		if ( 'all' === $full_filter['operator'] ) {
			return '( ' . implode( ' AND ', array_map( function ( $id ) use ( $some ) {
				return $some( array( $id ) );
			}, $ids ) ) . ' )';
		}

		return ( 'none' === $full_filter['operator'] ? 'NOT ' : '' ) . $some( $ids );
	}

	/**
	 * Whether prediction rows run: WooCommerce is on and the installed Pro says it offers them.
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	public static function predictionFiltersAvailable() {
		$pro = 'MailMintPro\\Mint\\Internal\\Admin\\Segmentation\\FilterSegmentContacts';

		return MrmCommon::is_wc_active() && class_exists( $pro ) && method_exists( $pro, 'supports_prediction_filters' ) && $pro::supports_prediction_filters();
	}

	/**
	 * The churn risk names, in the order they are offered. They are estimates.
	 *
	 * @return string[] Key => label.
	 * @since 1.33.0
	 */
	public static function churnRiskLabels() {
		return array(
			'low'    => __( 'Low', 'mrm' ),
			'medium' => __( 'Medium', 'mrm' ),
			'high'   => __( 'High', 'mrm' ),
		);
	}

	/**
	 * What is wrong with a churn risk row, in words the user can act on.
	 *
	 * @param array $values The picked risk keys.
	 * @param array $settings The row's keys.
	 * @return string The problem, or empty when the row is fine.
	 * @since 1.33.0
	 */
	private static function churn_risk_problem( array $values, array $settings ) {
		if ( ! isset( $settings['operator'] ) || ! in_array( $settings['operator'], array( 'any', 'none' ), true ) ) {
			return __( 'Churn Risk: pick a match type (any of or none of).', 'mrm' );
		}

		foreach ( $values as $value ) {
			if ( ! is_string( $value ) || ! in_array( $value, self::CHURN_RISKS, true ) ) {
				return __( 'Churn Risk: one of the picked levels is not valid.', 'mrm' );
			}
		}

		return $values ? '' : __( 'Churn Risk: pick at least one level.', 'mrm' );
	}

	/**
	 * What is wrong with a days overdue, is overdue or estimated value row, in words the user can act on.
	 *
	 * @param string $condition One of the number or yes or no prediction conditions.
	 * @param array  $settings The row's keys.
	 * @return string The problem, or empty when the row is fine.
	 * @since 1.33.0
	 */
	private static function prediction_row_problem( $condition, array $settings ) {
		if ( 'wc_is_overdue' === $condition ) {
			return isset( $settings['operator'] ) && in_array( $settings['operator'], array( 'is_exist', 'is_not_exist' ), true ) ? '' : __( 'Is Overdue: pick yes or no.', 'mrm' );
		}

		$label    = 'wc_days_overdue' === $condition ? __( 'Days Overdue', 'mrm' ) : __( 'Estimated 12 Month Value', 'mrm' );
		$is_value = 'wc_est_value' === $condition;

		// These rows look at the latest prediction, so a time range means nothing and is refused.
		if ( ! empty( $settings['timeframe'] ) && 'all_time' !== $settings['timeframe'] ) {
			/* translators: %s: the field's label. */
			return sprintf( __( '%s has no time range. Use all time.', 'mrm' ), $label );
		}
		$operator = isset( $settings['number_operator'] ) ? $settings['number_operator'] : '';
		$top      = $is_value && 'top_percent' === $operator;
		if ( ! $top && ! in_array( $operator, self::NUMBER_OPERATORS, true ) ) {
			/* translators: %s: the field's label. */
			return sprintf( __( '%s: pick how to compare the number.', 'mrm' ), $label );
		}

		if ( $top ) {
			$percent = isset( $settings['number'] ) ? $settings['number'] : null;

			return self::is_percent( $percent ) ? '' : __( 'Estimated 12 Month Value: "In the top" takes a whole number from 1 to 99.', 'mrm' );
		}

		$number = self::row_number( isset( $settings['number'] ) ? $settings['number'] : null, $is_value );
		$end    = 'between_numbers' === $operator ? self::row_number( isset( $settings['number_end'] ) ? $settings['number_end'] : null, $is_value ) : 0;
		if ( null === $number || null === $end ) {
			return $is_value
				/* translators: %s: the field's label. */
				? sprintf( __( '%s: enter an amount from 0 to 1,000,000 with at most 2 decimals.', 'mrm' ), $label )
				/* translators: %s: the field's label. */
				: sprintf( __( '%s: enter a whole number from 0 to 1,000,000.', 'mrm' ), $label );
		}

		if ( 'between_numbers' === $operator && $end < $number ) {
			/* translators: %s: the field's label. */
			return sprintf( __( '%s: the second number cannot be smaller than the first.', 'mrm' ), $label );
		}

		return '';
	}

	/**
	 * Whether a prediction run has succeeded. Before the first one nothing is known, so the segment
	 * fails: otherwise a "none of" or "no" would reach everyone.
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	private function prediction_ready() {
		if ( get_option( PredictionScorer::LAST_RUN ) ) {
			return true;
		}
		$this->segment_row_failed = true;

		return false;
	}

	/**
	 * Contacts whose days overdue, overdue answer or estimated 12 month value passes the row. Only
	 * customers who have a prediction. Days overdue is worked out now, from the expected date and the
	 * site's date today, so it stays current between nightly runs.
	 *
	 * @param string $filter_name Field name.
	 * @param string $condition One of `wc_days_overdue`, `wc_is_overdue` and `wc_est_value`.
	 * @param array  $full_filter The whole row.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 */
	private function prediction_value_test( $filter_name, $condition, array $full_filter ) {
		global $wpdb;

		if ( self::PREDICTION_FILTERS[ $condition ] !== $filter_name || ! self::predictionFiltersAvailable() || '' !== self::prediction_row_problem( $condition, $full_filter ) || ! $this->prediction_ready() ) {
			return '';
		}

		$table = $wpdb->prefix . PredictionsSchema::$table_name;
		$today = current_time( 'Y-m-d' );

		if ( 'wc_is_overdue' === $condition ) {
			$test = $wpdb->prepare( 'pr.expected_next_date ' . ( 'is_exist' === $full_filter['operator'] ? '<' : '>=' ) . ' %s', $today ); // phpcs:ignore WordPress.DB.PreparedSQL
		} elseif ( 'wc_days_overdue' === $condition ) {
			$test = self::number_test( $wpdb->prepare( 'GREATEST( 0, DATEDIFF( %s, pr.expected_next_date ) )', $today ), $full_filter, $full_filter['number_operator'] ); // phpcs:ignore WordPress.DB.PreparedSQL
		} elseif ( 'top_percent' === $full_filter['number_operator'] ) {
			// The rank is taken over every customer with a prediction, contact or not, and customers level with the last one in are in too.
			$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( ! $count ) {
				return '';
			}
			$last = (int) ceil( $count * (int) $full_filter['number'] / 100 ) - 1;
			$test = "pr.est_value >= ( SELECT r.est_value FROM {$table} AS r ORDER BY r.est_value DESC LIMIT {$last}, 1 )";
		} else {
			$test = self::number_test( 'pr.est_value', $full_filter, $full_filter['number_operator'] );
		}

		return "c1.email IN ( SELECT pr.email_address FROM {$table} AS pr WHERE {$test} )";
	}

	private function wc_days_overdue( $filter_name, $filter_value, $full_filter = array() ) {
		return $this->prediction_value_test( $filter_name, 'wc_days_overdue', (array) $full_filter );
	}

	private function wc_is_overdue( $filter_name, $filter_value, $full_filter = array() ) {
		return $this->prediction_value_test( $filter_name, 'wc_is_overdue', (array) $full_filter );
	}

	private function wc_est_value( $filter_name, $filter_value, $full_filter = array() ) {
		return $this->prediction_value_test( $filter_name, 'wc_est_value', (array) $full_filter );
	}

	/**
	 * The stretch of days an expected next order date row asks for, as site local days, both ends
	 * included. "In the next N days" starts today.
	 *
	 * @param string $field One of the `PREDICTION_DATES`.
	 * @param string $condition The row's operator.
	 * @param array  $values The day or the number of days, first element.
	 * @param array  $settings The whole row, for `endDate`.
	 * @return array|null First and last day (`Y-m-d`), either may be empty for open. Null when the row is broken.
	 */
	private function prediction_date_bounds( $field, $condition, array $values, array $settings ) {
		if ( ! in_array( $condition, self::PREDICTION_DATES[ $field ], true ) ) {
			return null;
		}

		$value = reset( $values );
		// The AI tool sends a pick, `{ id, value, label }`, where the builder sends the value.
		$value = is_array( $value ) && isset( $value['value'] ) ? $value['value'] : $value;
		$value = is_scalar( $value ) ? (string) $value : '';
		$today = current_time( 'Y-m-d' );
		$shift = function ( $day, $days ) {
			return gmdate( 'Y-m-d', strtotime( "{$day} UTC" ) + $days * DAY_IN_SECONDS );
		};

		if ( in_array( $condition, array( 'in_the_last_days', 'more_than_days_ago', 'in_the_next_days' ), true ) ) {
			$most = 'in_the_next_days' === $condition ? 365 : 3650;
			if ( ! ctype_digit( $value ) || (int) $value < 1 || (int) $value > $most ) {
				return null;
			}
			$days = (int) $value;
			if ( 'in_the_next_days' === $condition ) {
				return array( $today, $shift( $today, $days ) );
			}

			return 'in_the_last_days' === $condition ? array( $shift( $today, -$days ), $today ) : array( '', $shift( $today, -$days - 1 ) );
		}

		$start = '' === $this->purchase_day( $value, '00:00:00', true ) ? '' : $value;
		$end   = 'in_the_between_dates' === $condition ? ( isset( $settings['endDate'] ) ? (string) $settings['endDate'] : '' ) : $start;
		$end   = '' === $this->purchase_day( $end, '00:00:00', true ) ? '' : $end;
		if ( '' === $start || '' === $end || $end < $start ) {
			return null;
		}

		if ( 'before' === $condition ) {
			return array( '', $shift( $start, -1 ) );
		}
		if ( 'after' === $condition ) {
			return array( $shift( $end, 1 ), '' );
		}

		return array( $start, $end );
	}

	/**
	 * Contacts whose expected next order date falls in the row's stretch of days. Only customers who
	 * have a prediction.
	 *
	 * @param string $field One of the `PREDICTION_DATES`.
	 * @param string $condition The row's operator.
	 * @param array  $values The day or the number of days.
	 * @param array  $full_filter The whole row.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 */
	private function prediction_date_match( $field, $condition, array $values, array $full_filter ) {
		global $wpdb;

		$bounds = self::predictionFiltersAvailable() ? $this->prediction_date_bounds( $field, $condition, $values, $full_filter ) : null;
		if ( null === $bounds || ! $this->prediction_ready() ) {
			return '';
		}

		$table = $wpdb->prefix . PredictionsSchema::$table_name;
		$test  = ( '' === $bounds[0] ? '' : $wpdb->prepare( ' AND pr.expected_next_date >= %s', $bounds[0] ) ) . ( '' === $bounds[1] ? '' : $wpdb->prepare( ' AND pr.expected_next_date <= %s', $bounds[1] ) ); // phpcs:ignore WordPress.DB.PreparedSQL

		return "c1.email IN ( SELECT pr.email_address FROM {$table} AS pr WHERE 1=1{$test} )";
	}

	/**
	 * Contacts whose estimated churn risk is (or is not) one of the picked levels. A contact with no
	 * prediction is in none of them.
	 *
	 * @param string $filter_name Field name. Only `churn_risk` is served.
	 * @param array  $filter_value Risk keys.
	 * @param array  $full_filter The whole row: `operator`.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_churn_risk( $filter_name, $filter_value, $full_filter = array() ) {
		global $wpdb;

		$values = (array) $filter_value;
		if ( 'churn_risk' !== $filter_name || ! self::predictionFiltersAvailable() || '' !== self::churn_risk_problem( $values, (array) $full_filter ) ) {
			return '';
		}

		// Before the first run nothing is known: fail the segment, or "none of" would reach everyone.
		if ( ! get_option( PredictionScorer::LAST_RUN ) ) {
			$this->segment_row_failed = true;

			return '';
		}

		$table = $wpdb->prefix . PredictionsSchema::$table_name;
		$in    = implode( ', ', array_fill( 0, count( $values ), '%s' ) );
		$list  = $wpdb->prepare( "SELECT pr.email_address FROM {$table} AS pr WHERE pr.churn_risk IN ( {$in} )", array_values( $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders

		return ( 'none' === $full_filter['operator'] ? 'c1.email NOT IN ( ' : 'c1.email IN ( ' ) . $list . ' )';
	}

	/**
	 * Whether engagement tier rows run: the installed Pro says it offers them. No WooCommerce needed.
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	public static function engagementFiltersAvailable() {
		$pro = 'MailMintPro\\Mint\\Internal\\Admin\\Segmentation\\FilterSegmentContacts';

		return class_exists( $pro ) && method_exists( $pro, 'supports_engagement_filters' ) && $pro::supports_engagement_filters();
	}

	/**
	 * The engagement tier names, in the order they are offered.
	 *
	 * @return string[] Key => label.
	 * @since 1.33.0
	 */
	public static function engagementTierLabels() {
		return array(
			'highly_engaged' => __( 'Highly engaged', 'mrm' ),
			'engaged'        => __( 'Engaged', 'mrm' ),
			'unengaged'      => __( 'Unengaged', 'mrm' ),
			'dormant'        => __( 'Dormant', 'mrm' ),
		);
	}

	/**
	 * What is wrong with an engagement tier row, in words the user can act on.
	 *
	 * @param array $values The picked tier keys.
	 * @param array $settings The row's keys.
	 * @return string The problem, or empty when the row is fine.
	 * @since 1.33.0
	 */
	private static function engagement_row_problem( array $values, array $settings ) {
		if ( ! isset( $settings['operator'] ) || ! in_array( $settings['operator'], array( 'any', 'none' ), true ) ) {
			return __( 'Engagement Tier: pick a match type (any of or none of).', 'mrm' );
		}

		foreach ( $values as $value ) {
			if ( ! is_string( $value ) || ! in_array( $value, self::ENGAGEMENT_TIERS, true ) ) {
				return __( 'Engagement Tier: one of the picked tiers is not valid.', 'mrm' );
			}
		}

		return $values ? '' : __( 'Engagement Tier: pick at least one tier.', 'mrm' );
	}

	/**
	 * Contacts in (or not in) the picked tiers. A contact with no tier is in none of them.
	 *
	 * @param string $filter_name Field name. Only `engagement_tier` is served.
	 * @param array  $filter_value Tier keys.
	 * @param array  $full_filter The whole row: `operator`.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function engagement_tier_is( $filter_name, $filter_value, $full_filter = array() ) {
		global $wpdb;

		$values = (array) $filter_value;
		if ( 'engagement_tier' !== $filter_name || ! self::engagementFiltersAvailable() || '' !== self::engagement_row_problem( $values, (array) $full_filter ) ) {
			return '';
		}

		// Before the first run, or with tracking off, nothing is known: "none of" must not reach everyone.
		if ( ! get_option( EngagementScorer::LAST_RUN ) || ! EngagementScorer::tracking_on() ) {
			$this->segment_row_failed = true;

			return '';
		}

		$tiers = $wpdb->prefix . EngagementTiersSchema::$table_name;
		$in    = implode( ', ', array_fill( 0, count( $values ), '%s' ) );
		$list  = $wpdb->prepare( "SELECT et.contact_id FROM {$tiers} AS et WHERE et.tier IN ( {$in} )", array_values( $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders

		return ( 'none' === $full_filter['operator'] ? 'c1.id NOT IN ( ' : 'c1.id IN ( ' ) . $list . ' )';
	}

	/**
	 * Whether membership rows run: WooCommerce is on and the installed Pro says it offers them. The
	 * Memberships plugin itself may be off, because saved rows keep reading the stored data (spec 0014).
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	public static function membershipFiltersAvailable() {
		$pro = 'MailMintPro\\Mint\\Internal\\Admin\\Segmentation\\FilterSegmentContacts';

		return MrmCommon::is_wc_active() && class_exists( $pro ) && method_exists( $pro, 'supports_membership_filters' ) && $pro::supports_membership_filters() && self::purchaseTimeframeAvailable();
	}

	/**
	 * What is wrong with a membership row, in words the user can act on.
	 *
	 * @param string $condition One of the `MEMBERSHIP_FILTERS`.
	 * @param array $values The picked status keys, or plan ids.
	 * @param array $settings The row's keys.
	 * @return string The problem, or empty when the row is fine.
	 * @since 1.33.0
	 */
	private function membership_row_problem( $condition, array $values, array $settings ) {
		if ( 'wc_member_plan' === $condition ) {
			$problem  = $this->purchase_row_problem(
				$values,
				$settings,
				array(
					'label' => __( 'Member of Plan', 'mrm' ),
					'one'   => __( 'plan', 'mrm' ),
					'many'  => __( 'plans', 'mrm' ),
				)
			);
			$statuses = isset( $settings['statuses'] ) ? (array) $settings['statuses'] : array();
			if ( '' === $problem && ! self::are_membership_statuses( $statuses ) ) {
				return __( 'Member of Plan: one of the picked statuses is not valid.', 'mrm' );
			}

			return $problem;
		}

		if ( ! isset( $settings['operator'] ) || ! in_array( $settings['operator'], array( 'any', 'none' ), true ) ) {
			return __( 'Membership Status: pick a match type (any of or none of).', 'mrm' );
		}

		if ( ! self::are_membership_statuses( $values ) ) {
			return __( 'Membership Status: one of the picked statuses is not valid.', 'mrm' );
		}

		return $values ? '' : __( 'Membership Status: pick at least one status.', 'mrm' );
	}

	/**
	 * The status keys a membership can have: the plugin's own list, or the core ones when it is off.
	 *
	 * @return string[]
	 * @since 1.33.0
	 */
	private static function membership_statuses() {
		return function_exists( 'wc_memberships_get_user_membership_statuses' ) ? array_keys( wc_memberships_get_user_membership_statuses() ) : self::MEMBERSHIP_STATUSES;
	}

	/**
	 * Whether every value is a membership status key.
	 *
	 * @param array $values Values as sent.
	 * @return bool
	 * @since 1.33.0
	 */
	private static function are_membership_statuses( array $values ) {
		$known = self::membership_statuses();
		foreach ( $values as $value ) {
			if ( ! is_string( $value ) || ! in_array( $value, $known, true ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The statuses that give a member access now, with their `wcm-` prefix.
	 *
	 * @return string[]
	 * @since 1.33.0
	 */
	private static function membership_access_statuses() {
		if ( ! function_exists( 'wc_memberships' ) ) {
			return array( 'wcm-active', 'wcm-complimentary', 'wcm-pending', 'wcm-free_trial' );
		}

		$access = array();
		foreach ( wc_memberships()->get_user_memberships_instance()->get_active_access_membership_statuses() as $status ) {
			$access[] = 0 === strpos( $status, 'wcm-' ) ? $status : "wcm-{$status}";
		}

		return array_values( array_intersect( $access, self::membership_statuses() ) );
	}

	/**
	 * The account emails of the members whose membership is in some statuses (spec 0014, AC-2). The
	 * caller does not wrap the list, so the collation sits on its select.
	 *
	 * @param string[] $statuses Status keys, with their `wcm-` prefix.
	 * @param string   $test     Prepared SQL on the memberships alias `m`, starting with ` AND`.
	 * @param string   $join     SQL of a join the test reads from, starting with ` INNER JOIN`.
	 * @return string SELECT of one `email` column.
	 * @since 1.33.0
	 */
	private function membership_email_list( array $statuses, $test = '', $join = '' ) {
		global $wpdb;

		$in      = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
		$collate = self::collate_to( $wpdb->users, 'user_email', $wpdb->prefix . 'mint_contacts', 'email' );

		// An empty email is left out, as one NULL would make "none of" match nobody.
		return $wpdb->prepare( "SELECT u.user_email{$collate} FROM {$wpdb->posts} AS m INNER JOIN {$wpdb->users} AS u ON u.ID = m.post_author{$join} WHERE m.post_type = 'wc_user_membership' AND m.post_status IN ( {$in} ) AND u.user_email <> ''", $statuses ) . $test; // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
	}

	/**
	 * Contacts with (or without) a membership in one of the picked statuses (spec 0014, AC-4).
	 *
	 * @param string $filter_name Field name. Only `member_status` is served.
	 * @param array  $filter_value Status keys.
	 * @param array  $full_filter The whole row: `operator`.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_member_status( $filter_name, $filter_value, $full_filter = array() ) {
		$values = (array) $filter_value;
		if ( 'member_status' !== $filter_name || ! self::membershipFiltersAvailable() || '' !== $this->membership_row_problem( 'wc_member_status', $values, (array) $full_filter ) ) {
			return '';
		}

		return self::email_lists_match( array( $this->membership_email_list( array_values( array_unique( $values ) ) ) ), $full_filter['operator'], false );
	}

	/**
	 * Contacts who are (or are not) members of the picked plans. The plan and the status are checked on
	 * the same membership. No picked status means the ones that give access (spec 0014, AC-5).
	 *
	 * @param string $filter_name Field name. Only `member_plan` is served.
	 * @param array  $filter_value Plan ids.
	 * @param array  $full_filter The whole row: `operator` and `statuses`.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_member_plan( $filter_name, $filter_value, $full_filter = array() ) {
		$values = (array) $filter_value;
		if ( 'member_plan' !== $filter_name || ! self::membershipFiltersAvailable() || '' !== $this->membership_row_problem( 'wc_member_plan', $values, (array) $full_filter ) ) {
			return '';
		}

		$statuses = ! empty( $full_filter['statuses'] ) ? (array) $full_filter['statuses'] : self::membership_access_statuses();

		return $this->membership_plan_match( array_values( array_unique( array_map( 'absint', $values ) ) ), $full_filter['operator'], $statuses );
	}

	/**
	 * The test of a plan row. "All of" groups one list, in place of one list per plan.
	 *
	 * @param int[]    $ids Plan ids.
	 * @param string   $operator `any`, `all` or `none`.
	 * @param string[] $statuses Status keys.
	 * @return string SQL.
	 * @since 1.33.0
	 */
	private function membership_plan_match( array $ids, $operator, array $statuses ) {
		$test = ' AND m.post_parent IN ( ' . implode( ', ', array_map( 'absint', $ids ) ) . ' )';
		if ( 'all' === $operator ) {
			$test .= ' GROUP BY u.user_email HAVING COUNT( DISTINCT m.post_parent ) = ' . count( $ids );
		}

		return self::email_lists_match( array( $this->membership_email_list( $statuses, $test ) ), 'none' === $operator ? 'none' : 'any', false );
	}

	/**
	 * The SQL of a membership date row, or empty when it cannot run.
	 *
	 * @param string $field One of the `MEMBERSHIP_DATES`.
	 * @param string $condition The row's operator.
	 * @param array  $values The day or the number of days.
	 * @param array  $full_filter The whole row.
	 * @return string SQL.
	 * @since 1.33.0
	 */
	private function membership_date_match( $field, $condition, array $values, array $full_filter ) {
		$bounds = self::membershipFiltersAvailable() ? $this->date_bounds( self::MEMBERSHIP_DATES[ $field ][1], $condition, $values, $full_filter ) : null;

		return null === $bounds ? '' : $this->membership_date_sql( $field, $bounds[0], $bounds[1] );
	}

	/**
	 * The query of a membership date row (spec 0014, AC-6 and AC-7). A start date counts in every
	 * status. An end date still to come counts for members with access; a past one for those and for
	 * expired ones, so nobody who cancelled or paused is reminded.
	 *
	 * @param string $field One of the `MEMBERSHIP_DATES`.
	 * @param string $from First moment in GMT, or empty.
	 * @param string $to Last moment in GMT, or empty.
	 * @return string SQL.
	 * @since 1.33.0
	 */
	private function membership_date_sql( $field, $from, $to ) {
		global $wpdb;

		$join = $wpdb->prepare( " INNER JOIN {$wpdb->postmeta} AS d ON d.post_id = m.ID AND d.meta_key = %s", self::MEMBERSHIP_DATES[ $field ][0] ); // phpcs:ignore WordPress.DB.PreparedSQL
		// An unset date is stored empty, which sorts before every real date.
		$test  = " AND d.meta_value >= '1000-01-01'";
		$test .= '' === $from ? '' : $wpdb->prepare( ' AND d.meta_value >= %s', $from );
		$test .= '' === $to ? '' : $wpdb->prepare( ' AND d.meta_value <= %s', $to );

		$statuses = self::membership_statuses();
		if ( 'member_expiry_date' === $field ) {
			$statuses = array_values( array_unique( array_merge( self::membership_access_statuses(), array( 'wcm-expired' ) ) ) );
			$test    .= $wpdb->prepare( " AND ( m.post_status <> 'wcm-expired' OR d.meta_value <= %s )", gmdate( 'Y-m-d H:i:s', current_time( 'timestamp', true ) ) ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
		}

		return self::email_lists_match( array( $this->membership_email_list( $statuses, $test, $join ) ), 'any', false );
	}

	/**
	 * Whether subscription rows run: WooCommerce is on and the installed Pro says it offers them. The
	 * Subscriptions plugin itself may be off, because saved rows keep reading the stored data (spec 0013).
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	public static function subscriptionFiltersAvailable() {
		$pro = 'MailMintPro\\Mint\\Internal\\Admin\\Segmentation\\FilterSegmentContacts';

		return MrmCommon::is_wc_active() && class_exists( $pro ) && method_exists( $pro, 'supports_subscription_filters' ) && $pro::supports_subscription_filters() && self::purchaseTimeframeAvailable();
	}

	/**
	 * What is wrong with a subscription row, in words the user can act on.
	 *
	 * @param string $condition One of the `SUBSCRIPTION_FILTERS`.
	 * @param array  $values The picked status keys or product ids, as sent.
	 * @param array $settings The row's keys.
	 * @return string The problem, or empty when the row is fine.
	 * @since 1.33.0
	 */
	private function subscription_row_problem( $condition, array $values, array $settings ) {
		if ( 'wc_sub_renewals' === $condition ) {
			return $this->number_row_problem( $condition, $values, $settings );
		}

		if ( 'wc_sub_product' === $condition ) {
			$problem  = $this->purchase_row_problem( $values, $settings, array( 'label' => __( 'Subscribed to Product', 'mrm' ) ) );
			$statuses = isset( $settings['statuses'] ) ? (array) $settings['statuses'] : array();
			if ( '' === $problem && ! self::are_subscription_statuses( $statuses ) ) {
				return __( 'Subscribed to Product: one of the picked statuses is not valid.', 'mrm' );
			}

			return $problem;
		}

		if ( ! isset( $settings['operator'] ) || ! in_array( $settings['operator'], array( 'any', 'none' ), true ) ) {
			return __( 'Subscription Status: pick a match type (any of or none of).', 'mrm' );
		}

		if ( ! $values || ! self::are_subscription_statuses( $values ) ) {
			return __( 'Subscription Status: pick at least one status.', 'mrm' );
		}

		return '';
	}

	/**
	 * The status keys a subscription can have: the plugin's own list, or the core ones when it is off.
	 *
	 * @return string[]
	 * @since 1.33.0
	 */
	private static function subscription_statuses() {
		return function_exists( 'wcs_get_subscription_statuses' ) ? array_keys( wcs_get_subscription_statuses() ) : self::SUBSCRIPTION_STATUSES;
	}

	/**
	 * Whether every value is a subscription status key.
	 *
	 * @param array $values Values as sent.
	 * @return bool
	 * @since 1.33.0
	 */
	private static function are_subscription_statuses( array $values ) {
		$known = self::subscription_statuses();
		foreach ( $values as $value ) {
			if ( ! is_string( $value ) || ! in_array( $value, $known, true ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether WooCommerce keeps orders, and so subscriptions, in its own tables (HPOS) rather than in posts.
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	private static function subscriptions_in_order_tables() {
		return class_exists( 'Automattic\\WooCommerce\\Utilities\\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/**
	 * The emails of the subscriptions in some statuses: one list by billing email, one by account email.
	 * A list is not wrapped by the caller, so the collation sits on its outer select (spec 0013, AC-2).
	 *
	 * @param string[] $statuses Status keys, with their `wc-` prefix.
	 * @param string   $test     Prepared SQL on the subscriptions alias `s`, starting with ` AND`.
	 * @param bool     $pairs    True to select `email` and `subscription_id`, with no collation, for a caller that groups them.
	 * @return string[] Two SELECTs of one `email` column.
	 * @since 1.33.0
	 */
	private function subscription_email_lists( array $statuses, $test = '', $pairs = false ) {
		global $wpdb;

		$in = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );

		if ( self::subscriptions_in_order_tables() ) {
			$orders  = $wpdb->prefix . 'wc_orders';
			$from    = "{$orders} AS s";
			$account = "{$from} INNER JOIN {$wpdb->users} AS u ON u.ID = s.customer_id AND s.customer_id > 0";
			$where   = "s.type = 'shop_subscription' AND s.status IN ( {$in} )";
			$billing = array( $from, 's.billing_email', $orders, 'billing_email' );
		} else {
			$from    = "{$wpdb->posts} AS s";
			$account = "{$from} INNER JOIN {$wpdb->postmeta} AS m ON m.post_id = s.ID AND m.meta_key = '_customer_user' INNER JOIN {$wpdb->users} AS u ON u.ID = m.meta_value";
			$where   = "s.post_type = 'shop_subscription' AND s.post_status IN ( {$in} )";
			// Cut to the length of an email: MySQL cannot build a list from a long text column, and then runs it again for each contact.
			$billing = array( "{$from} INNER JOIN {$wpdb->postmeta} AS b ON b.post_id = s.ID AND b.meta_key = '_billing_email'", 'LEFT( b.meta_value, 254 )', $wpdb->postmeta, 'meta_value' );
		}

		$lists = array();
		foreach ( array( $billing, array( $account, 'u.user_email', $wpdb->users, 'user_email' ) ) as $source ) {
			list( $tables, $column, $table, $name ) = $source;

			$select = $pairs ? "{$column} AS email, s.ID AS subscription_id" : $column . self::collate_to( $table, $name, $wpdb->prefix . 'mint_contacts', 'email' );
			// An empty or missing email is left out: one NULL would make "none of" match nobody.
			$lists[] = $wpdb->prepare( "SELECT {$select} FROM {$tables} WHERE {$where} AND {$column} <> ''", $statuses ) . $test; // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
		}

		return $lists;
	}

	/**
	 * Contacts with (or without) a subscription in one of the picked statuses (spec 0013, AC-4).
	 *
	 * @param string $filter_name Field name. Only `sub_status` is served.
	 * @param array  $filter_value Status keys.
	 * @param array  $full_filter The whole row: `operator`.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_sub_status( $filter_name, $filter_value, $full_filter = array() ) {
		$values = (array) $filter_value;
		if ( 'sub_status' !== $filter_name || ! self::subscriptionFiltersAvailable() || '' !== $this->subscription_row_problem( 'wc_sub_status', $values, (array) $full_filter ) ) {
			return '';
		}

		return self::email_lists_match( $this->subscription_email_lists( array_values( array_unique( $values ) ) ), $full_filter['operator'], false );
	}

	/**
	 * Contacts with (or without) a subscription to the picked products. The product and the status are
	 * checked on the same subscription. No picked status means any but pending (spec 0013, AC-5).
	 *
	 * @param string $filter_name Field name. Only `sub_product` is served.
	 * @param array  $filter_value Product or variation ids.
	 * @param array  $full_filter The whole row: `operator` and `statuses`.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_sub_product( $filter_name, $filter_value, $full_filter = array() ) {
		$values = (array) $filter_value;
		if ( 'sub_product' !== $filter_name || ! self::subscriptionFiltersAvailable() || '' !== $this->subscription_row_problem( 'wc_sub_product', $values, (array) $full_filter ) ) {
			return '';
		}

		$statuses = isset( $full_filter['statuses'] ) ? (array) $full_filter['statuses'] : array();

		return $this->subscription_product_match( array_map( 'absint', $values ), $full_filter['operator'], $statuses );
	}

	/**
	 * The test of a subscribed product row. A product id covers its variations and a variation id only
	 * itself: post ids are unique, so matching either item key is exact, also for a deleted product.
	 *
	 * @param int[]    $ids Product or variation ids.
	 * @param string   $operator `any`, `all` or `none`.
	 * @param string[] $statuses Status keys, empty for any but pending.
	 * @return string SQL.
	 * @since 1.33.0
	 */
	private function subscription_product_match( array $ids, $operator, array $statuses ) {
		global $wpdb;

		if ( ! $statuses ) {
			$statuses = array_values( array_diff( self::subscription_statuses(), array( 'wc-pending' ) ) );
		}
		$ids = array_values( array_unique( $ids ) );

		$lists = function ( array $picked ) use ( $wpdb, $statuses ) {
			$in    = "'" . implode( "', '", array_map( 'absint', $picked ) ) . "'";
			$items = "{$wpdb->prefix}woocommerce_order_items AS i INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta AS im ON im.order_item_id = i.order_item_id";

			return $this->subscription_email_lists( $statuses, " AND s.ID IN ( SELECT i.order_id FROM {$items} WHERE i.order_item_type = 'line_item' AND im.meta_key IN ( '_product_id', '_variation_id' ) AND im.meta_value IN ( {$in} ) )" );
		};

		if ( 'all' === $operator ) {
			// Every product, not necessarily on one subscription.
			$each = array();
			foreach ( $ids as $id ) {
				$each[] = self::email_lists_match( $lists( array( $id ) ), 'any', false );
			}

			return implode( ' AND ', $each );
		}

		return self::email_lists_match( $lists( $ids ), $operator, false );
	}

	/**
	 * Contacts by how many renewals they paid, added over all their subscriptions (spec 0013, AC-9).
	 *
	 * @param string $filter_name Field name. Only `sub_renewals` is served.
	 * @param array  $filter_value Unused: the row picks nothing.
	 * @param array  $full_filter The whole row: `number_operator`, `number` and `number_end`.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_sub_renewals( $filter_name, $filter_value, $full_filter = array() ) {
		$full_filter = (array) $full_filter;
		if ( 'sub_renewals' !== $filter_name || ! self::subscriptionFiltersAvailable() || '' !== $this->subscription_row_problem( 'wc_sub_renewals', array(), $full_filter ) || ! $this->order_index_ready() ) {
			return '';
		}

		return $this->subscription_renewal_match( $full_filter );
	}

	/**
	 * The query of a renewal count. Only people with a subscription that is not pending are looked at,
	 * so "less than 2" never matches someone who never subscribed. A renewal order counts once, however
	 * many subscriptions it renews, and only when the order index counts it as a purchase.
	 *
	 * @param array $full_filter The whole row, already checked.
	 * @return string SQL.
	 * @since 1.33.0
	 */
	private function subscription_renewal_match( array $full_filter ) {
		global $wpdb;

		$hpos   = self::subscriptions_in_order_tables();
		$meta   = $hpos ? $wpdb->prefix . 'wc_orders_meta' : $wpdb->postmeta;
		$owner  = $hpos ? 'order_id' : 'post_id';
		$orders = $wpdb->prefix . WCOrderIndexSchema::$table_name;

		// An order that renews two subscriptions is given to one of them, so it counts once. Grouping also
		// keeps MySQL from merging the list, which would read every renewal again for each subscription.
		$each = "SELECT MIN( CAST( m.meta_value AS UNSIGNED ) ) AS subscription_id FROM {$meta} AS m INNER JOIN {$orders} AS o ON o.order_id = m.{$owner} WHERE m.meta_key = '_subscription_renewal' AND " . CountedStatuses::sql( 'o' ) . " GROUP BY m.{$owner}";
		$paid = "SELECT n.subscription_id, COUNT(*) AS paid FROM ( {$each} ) AS n GROUP BY n.subscription_id";

		$statuses = array_values( array_diff( self::subscription_statuses(), array( 'wc-pending' ) ) );
		$pairs    = implode( ' UNION ', $this->subscription_email_lists( $statuses, '', true ) );
		$collate  = self::collate_to( $wpdb->users, 'user_email', $wpdb->prefix . 'mint_contacts', 'email' );
		$test     = self::number_test( 'COALESCE( SUM( r.paid ), 0 )', $full_filter, $full_filter['number_operator'] );

		return "c1.email IN ( SELECT x.email{$collate} FROM ( {$pairs} ) AS x LEFT JOIN ( {$paid} ) AS r ON r.subscription_id = x.subscription_id GROUP BY x.email HAVING {$test} )";
	}

	/**
	 * The stretch of time a subscription date row asks for, in GMT. Days are site days (spec 0013, AC-10).
	 *
	 * @param string $field One of the `SUBSCRIPTION_DATES`.
	 * @param string $condition The row's operator.
	 * @param array  $values The day or the number of days, first element.
	 * @param array  $settings The whole row, for `endDate`.
	 * @return array|null First and last moment, either may be empty for open. Null when the row is broken.
	 * @since 1.33.0
	 */
	private function subscription_date_bounds( $field, $condition, array $values, array $settings ) {
		return $this->date_bounds( self::SUBSCRIPTION_DATES[ $field ][1], $condition, $values, $settings );
	}

	/**
	 * The stretch of time a date row asks for, in GMT, for the subscription and membership date fields.
	 *
	 * @param string[] $operators The operators the field takes.
	 * @param string   $condition The row's operator.
	 * @param array    $values The day or the number of days, first element.
	 * @param array    $settings The whole row, for `endDate`.
	 * @return array|null First and last moment, either may be empty for open. Null when the row is broken.
	 * @since 1.33.0
	 */
	private function date_bounds( array $operators, $condition, array $values, array $settings ) {
		if ( ! in_array( $condition, $operators, true ) ) {
			return null;
		}

		$value = reset( $values );
		// The AI tool sends a pick, `{ id, value, label }`, where the builder sends the value.
		$value = is_array( $value ) && isset( $value['value'] ) ? $value['value'] : $value;
		$value = is_scalar( $value ) ? (string) $value : '';
		$now   = current_time( 'timestamp', true ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
		$gmt   = gmdate( 'Y-m-d H:i:s', $now );

		if ( in_array( $condition, array( 'in_the_last_days', 'more_than_days_ago', 'in_the_next_days' ), true ) ) {
			$most = 'in_the_next_days' === $condition ? 365 : 3650;
			if ( ! ctype_digit( $value ) || (int) $value < 1 || (int) $value > $most ) {
				return null;
			}
			$days = (int) $value * ( 'in_the_next_days' === $condition ? DAY_IN_SECONDS : -DAY_IN_SECONDS );
			$day  = wp_date( 'Y-m-d', $now + $days );

			if ( 'in_the_next_days' === $condition ) {
				return array( $gmt, get_gmt_from_date( "{$day} 23:59:59" ) );
			}

			// Both "last" operators count up to now, never later today.
			return 'in_the_last_days' === $condition
				? array( get_gmt_from_date( "{$day} 00:00:00" ), $gmt )
				: array( '', get_gmt_from_date( gmdate( 'Y-m-d H:i:s', strtotime( "{$day} 00:00:00 UTC" ) - 1 ) ) );
		}

		$start = $this->purchase_day( $value, '00:00:00' );
		$end   = $this->purchase_day( 'in_the_between_dates' === $condition ? ( isset( $settings['endDate'] ) ? $settings['endDate'] : '' ) : $value, '23:59:59' );
		if ( '' === $start || '' === $end || $end < $start ) {
			return null;
		}

		if ( 'before' === $condition ) {
			return array( '', gmdate( 'Y-m-d H:i:s', strtotime( "{$start} UTC" ) - 1 ) );
		}
		if ( 'after' === $condition ) {
			return array( gmdate( 'Y-m-d H:i:s', strtotime( "{$end} UTC" ) + 1 ), '' );
		}

		return array( $start, $end );
	}

	/**
	 * Contacts with a subscription whose date falls in the row's stretch of time (spec 0013, AC-6 to AC-10).
	 * Next payment and trial end look at active subscriptions only, end date at all but switched, and
	 * pending ones never count. An unset date never matches, except that a start falls back to the day
	 * the subscription was created, as WooCommerce does.
	 *
	 * @param string $field One of the `SUBSCRIPTION_DATES`.
	 * @param string $condition The row's operator.
	 * @param array  $values The day or the number of days.
	 * @param array  $full_filter The whole row.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function subscription_date_match( $field, $condition, array $values, array $full_filter ) {
		$bounds = self::subscriptionFiltersAvailable() ? $this->subscription_date_bounds( $field, $condition, $values, $full_filter ) : null;

		return null === $bounds ? '' : $this->subscription_date_sql( $field, $bounds[0], $bounds[1] );
	}

	/**
	 * The query of a subscription date row.
	 *
	 * @param string $field One of the `SUBSCRIPTION_DATES`.
	 * @param string $from First moment in GMT, or empty.
	 * @param string $to Last moment in GMT, or empty.
	 * @return string SQL.
	 * @since 1.33.0
	 */
	private function subscription_date_sql( $field, $from, $to ) {
		global $wpdb;

		if ( 'sub_next_payment' === $field || 'sub_trial_end' === $field ) {
			$statuses = array( 'wc-active' );
		} else {
			$out      = 'sub_end_date' === $field ? array( 'wc-pending', 'wc-switched' ) : array( 'wc-pending' );
			$statuses = array_values( array_diff( self::subscription_statuses(), $out ) );
		}

		$hpos  = self::subscriptions_in_order_tables();
		$table = $hpos ? $wpdb->prefix . 'wc_orders_meta' : $wpdb->postmeta;
		$owner = $hpos ? 'order_id' : 'post_id';
		// An unset date is stored as 0, which sorts before every real date.
		$stored = $wpdb->prepare( "FROM {$table} AS d WHERE d.meta_key = %s AND d.meta_value >= '1000-01-01'", self::SUBSCRIPTION_DATES[ $field ][0] ); // phpcs:ignore WordPress.DB.PreparedSQL

		$between = function ( $column ) use ( $wpdb, $from, $to ) {
			return ( '' === $from ? '' : $wpdb->prepare( " AND {$column} >= %s", $from ) ) . ( '' === $to ? '' : $wpdb->prepare( " AND {$column} <= %s", $to ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		};

		if ( 'sub_start_date' === $field ) {
			$created = $hpos ? 's.date_created_gmt' : 's.post_date_gmt';
			$test    = $between( "COALESCE( ( SELECT d.meta_value {$stored} AND d.{$owner} = s.ID LIMIT 1 ), {$created} )" );
		} else {
			$test = " AND s.ID IN ( SELECT d.{$owner} {$stored}" . $between( 'd.meta_value' ) . ' )';
		}

		return self::email_lists_match( $this->subscription_email_lists( $statuses, $test ), 'any', false );
	}

	/**
	 * "In the next N days". Only the subscription date fields offer it, and `fragment()` runs those by
	 * their field, so any other field that reaches here matches nobody.
	 *
	 * @return string Empty: the engine reads that as "match nobody".
	 * @since 1.33.0
	 */
	private function in_the_next_days() {
		return '';
	}

	/**
	 * Whether review rows run: the installed Pro must say it offers them.
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	public static function reviewFiltersAvailable() {
		$pro = 'MailMintPro\\Mint\\Internal\\Admin\\Segmentation\\FilterSegmentContacts';

		return class_exists( $pro ) && method_exists( $pro, 'supports_review_filters' ) && $pro::supports_review_filters() && self::purchaseTimeframeAvailable();
	}

	/**
	 * Products the contact with this email bought in a counted order and has not reviewed (spec 0012, AC-11).
	 *
	 * The products are published with reviews open, newest order first. A review counts when it is
	 * approved or pending and under the billing or account email of the order that holds the product.
	 *
	 * @param string $email The contact's email.
	 * @param int    $limit How many products, 1 to 20.
	 * @return int[] Product ids.
	 * @since 1.33.0
	 */
	public static function unreviewedProductIds( $email, $limit = 5 ) {
		global $wpdb;

		if ( ! is_email( $email ) || ! self::store_reviews_on() || ! OrderIndexBuilder::is_complete() ) {
			return array();
		}

		$limit  = max( 1, min( 20, (int) $limit ) );
		$orders = $wpdb->prefix . WCOrderIndexSchema::$table_name;
		$lines  = $wpdb->prefix . WCOrderIndexSchema::$lines_table_name;
		// phpcs:ignore WordPress.DB.PreparedSQL
		$mine   = $wpdb->prepare( '( o.billing_email = %s OR o.account_email = %s )', $email, $email );
		$bought = $wpdb->get_results( "SELECT l.product_id, o.billing_email, o.account_email FROM `{$orders}` AS o INNER JOIN `{$lines}` AS l ON l.order_id = o.order_id AND l.line_type = 'product' " . self::reviewable_join() . " WHERE {$mine} AND " . CountedStatuses::sql( 'o' ) . ' ORDER BY o.created_gmt DESC, o.order_id DESC' ); // phpcs:ignore WordPress.DB
		if ( ! $bought ) {
			return array();
		}

		$emails = array();
		foreach ( $bought as $row ) {
			$emails[ strtolower( $row->billing_email ) ] = true;
			$emails[ strtolower( $row->account_email ) ] = true;
		}
		unset( $emails[''] );

		$translations = self::review_translations();
		$products     = array_map( 'intval', array_column( $bought, 'product_id' ) );
		$posts        = array_merge( $products, array_keys( array_intersect( $translations, $products ) ) );
		$post_in      = implode( ',', array_unique( $posts ) );
		$email_in     = implode( ',', array_fill( 0, count( $emails ), '%s' ) );
		$is_review    = "c.comment_type IN ( 'review', 'comment', '' ) AND c.comment_parent = 0 AND c.comment_approved IN ( '1', '0' ) AND c.comment_post_ID IN ( {$post_in} )";
		$sql          = "SELECT c.comment_author_email AS email, c.comment_post_ID AS product_id FROM {$wpdb->comments} AS c WHERE {$is_review} AND c.comment_author_email IN ( {$email_in} )
			UNION SELECT u.user_email, c.comment_post_ID FROM {$wpdb->comments} AS c INNER JOIN {$wpdb->users} AS u ON u.ID = c.user_id WHERE {$is_review} AND u.user_email IN ( {$email_in} )";

		$reviewed = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( $sql, array_merge( array_keys( $emails ), array_keys( $emails ) ) ) ) as $row ) { // phpcs:ignore WordPress.DB
			$product = (int) $row->product_id;
			$product = isset( $translations[ $product ] ) ? $translations[ $product ] : $product;

			$reviewed[ strtolower( $row->email ) ][ $product ] = true;
		}

		$found = array();
		foreach ( $bought as $row ) {
			$product = (int) $row->product_id;
			if ( empty( $reviewed[ strtolower( $row->billing_email ) ][ $product ] ) && empty( $reviewed[ strtolower( $row->account_email ) ][ $product ] ) ) {
				$found[ $product ] = $product;
				if ( count( $found ) === $limit ) {
					break;
				}
			}
		}

		return array_values( $found );
	}

	/**
	 * Whether the store takes reviews.
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	private static function store_reviews_on() {
		return 'yes' === get_option( 'woocommerce_enable_reviews', 'yes' );
	}

	/**
	 * Join that keeps only products a customer can review: published, with reviews open.
	 *
	 * @return string
	 * @since 1.33.0
	 */
	private static function reviewable_join() {
		global $wpdb;

		return "INNER JOIN {$wpdb->posts} AS p ON p.ID = l.product_id AND p.post_type = 'product' AND p.post_status = 'publish' AND p.comment_status = 'open'";
	}

	/**
	 * Translated products that hold reviews, with the product each one counts for.
	 *
	 * @return int[] Translation id => default language id. Empty without WPML.
	 * @since 1.33.0
	 */
	private static function review_translations() {
		global $wpdb;

		if ( ! WPMLHelper::is_active() ) {
			return array();
		}

		$map = array();
		$ids = $wpdb->get_col( "SELECT DISTINCT c.comment_post_ID FROM {$wpdb->comments} AS c INNER JOIN {$wpdb->posts} AS p ON p.ID = c.comment_post_ID AND p.post_type = 'product' WHERE c.comment_type IN ( 'review', 'comment', '' ) AND c.comment_parent = 0" ); // phpcs:ignore WordPress.DB
		foreach ( $ids as $id ) {
			$default = WPMLHelper::default_lang_post_id( $id, 'product' );
			if ( (int) $id !== $default ) {
				$map[ (int) $id ] = $default;
			}
		}

		return $map;
	}

	/**
	 * The product ids picked in a review row, as reviews and order lines hold them: a variation is read as its parent.
	 *
	 * @param array $values Picked ids.
	 * @return int[]
	 * @since 1.33.0
	 */
	private static function review_product_ids( array $values ) {
		$ids = array();
		foreach ( array_map( 'absint', $values ) as $id ) {
			if ( 'product_variation' === get_post_type( $id ) ) {
				$id = (int) wp_get_post_parent_id( $id );
			}
			$ids[] = WPMLHelper::default_lang_post_id( $id, 'product' );
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * A `COLLATE` clause for comparing one column with another, only when their collations differ.
	 *
	 * Without a difference there is none: on MySQL 8.4 a needless one can drop a test from a `SELECT *` (spec 0010).
	 *
	 * @param string $from_table The table of the value compared.
	 * @param string $from_column Its column.
	 * @param string $to_table The table of the column it is compared with.
	 * @param string $to_column That column.
	 * @return string
	 * @since 1.33.0
	 */
	private static function collate_to( $from_table, $from_column, $to_table, $to_column ) {
		global $wpdb;
		static $seen = array();

		$found = array();
		foreach ( array( array( $from_table, $from_column ), array( $to_table, $to_column ) ) as $pair ) {
			$key = $pair[0] . '.' . $pair[1];
			if ( ! isset( $seen[ $key ] ) ) {
				$column       = $wpdb->get_row( $wpdb->prepare( 'SHOW FULL COLUMNS FROM %i LIKE %s', $pair[0], $pair[1] ) );
				$seen[ $key ] = $column && ! empty( $column->Collation ) && preg_match( '/^[a-z0-9_]+$/i', $column->Collation ) ? $column->Collation : '';
			}
			$found[] = $seen[ $key ];
		}

		return '' === $found[1] || $found[0] === $found[1] ? '' : " COLLATE {$found[1]}";
	}

	/**
	 * Product reviews as one row for each email a review belongs to: the email it was written with, and
	 * the current email of the user who wrote it. A review under both is one row.
	 *
	 * @param string $approved The `comment_approved` values that count, already quoted.
	 * @param string $tests Prepared tests on the comment alias `c`, starting with `AND`, or empty.
	 * @param string $join A prepared join on `c`, or empty.
	 * @param bool   $pairs Only the (email, product) pairs are wanted and repeats do no harm, so the
	 *                      join on posts and the removal of repeats are left out. Both are slow on many reviews.
	 * @return string SQL that selects `email`, `review_id` and `product_id`.
	 * @since 1.33.0
	 */
	private static function review_source( $approved, $tests = '', $join = '', $pairs = false ) {
		global $wpdb;

		$product = 'c.comment_post_ID';
		$map     = self::review_translations();
		if ( $map ) {
			$when = '';
			foreach ( $map as $translation => $default ) {
				$when .= sprintf( ' WHEN %d THEN %d', $translation, $default );
			}
			$product = "CASE c.comment_post_ID{$when} ELSE c.comment_post_ID END";
		}

		$columns = "c.comment_ID AS review_id, {$product} AS product_id";
		$posts   = $pairs ? '' : "INNER JOIN {$wpdb->posts} AS p ON p.ID = c.comment_post_ID AND p.post_type = 'product'";
		$from    = "FROM {$wpdb->comments} AS c {$posts} {$join}";
		$union   = $pairs ? 'UNION ALL' : 'UNION';
		$where   = "WHERE c.comment_type IN ( 'review', 'comment', '' ) AND c.comment_parent = 0 AND c.comment_approved IN ( {$approved} ){$tests}";

		return "SELECT c.comment_author_email AS email, {$columns} {$from} {$where} {$union} SELECT u.user_email AS email, {$columns} {$from} INNER JOIN {$wpdb->users} AS u ON u.ID = c.user_id {$where}";
	}

	/**
	 * The emails of a review source, ready for `c1.email IN ( ... )`.
	 *
	 * @param string $source SQL of `review_source()`.
	 * @param string $having A test on an email's group of reviews, or empty.
	 * @return string SQL that selects one column.
	 * @since 1.33.0
	 */
	private static function review_emails( $source, $having = '' ) {
		global $wpdb;

		$collate = self::collate_to( $wpdb->comments, 'comment_author_email', $wpdb->prefix . 'mint_contacts', 'email' );
		$group   = '' === $having ? '' : " GROUP BY r.email HAVING {$having}";

		return "SELECT r.email{$collate} FROM ( {$source} ) AS r WHERE r.email <> ''{$group}";
	}

	/**
	 * What is wrong with a review row, in words the user can act on.
	 *
	 * @param string $condition One of the `REVIEW_FILTERS`.
	 * @param array  $values The picked stars or product ids, as sent.
	 * @param array  $settings The row's keys.
	 * @return string The problem, or empty when the row is fine.
	 * @since 1.33.0
	 */
	private function review_row_problem( $condition, array $values, array $settings ) {
		if ( 'wc_review_count' === $condition ) {
			return $this->number_row_problem( $condition, $values, $settings );
		}

		if ( 'wc_reviewed_product' === $condition ) {
			return $this->purchase_row_problem( $values, $settings, array( 'label' => __( 'Reviewed Product', 'mrm' ) ) );
		}

		if ( 'wc_review_rating' === $condition ) {
			if ( ! isset( $settings['operator'] ) || ! in_array( $settings['operator'], array( 'any', 'none' ), true ) ) {
				return __( 'Review Rating: pick a match type (any of or none of).', 'mrm' );
			}
			if ( ! $values || array_filter(
				$values,
				function ( $value ) {
					return ! is_scalar( $value ) || ! in_array( (string) $value, array( '1', '2', '3', '4', '5' ), true );
				}
			) ) {
				return __( 'Review Rating: pick at least one star rating from 1 to 5.', 'mrm' );
			}
			if ( null === $this->purchase_window( $settings ) ) {
				return __( 'Review Rating: check the time range. The number must be a whole number from 1 to 3650, each date must be a real date, and the end date cannot be before the start date.', 'mrm' );
			}

			return '';
		}

		$days = array();
		foreach ( array( 'days', 'days_to' ) as $key ) {
			$raw    = isset( $settings[ $key ] ) && is_scalar( $settings[ $key ] ) ? (string) $settings[ $key ] : '';
			$days[] = ctype_digit( $raw ) ? (int) $raw : 0;
		}
		if ( $days[0] < 1 || $days[0] > 365 || $days[1] < 1 || $days[1] > 365 || $days[1] < $days[0] ) {
			return __( 'Bought but Not Reviewed: enter two whole numbers of days from 1 to 365, the second not smaller than the first.', 'mrm' );
		}

		if ( count( $values ) > 50 ) {
			return __( 'Bought but Not Reviewed: pick 50 products or fewer.', 'mrm' );
		}

		foreach ( $values as $value ) {
			if ( ! is_scalar( $value ) || ! ctype_digit( (string) $value ) || (int) $value < 1 ) {
				return __( 'Bought but Not Reviewed: one of the picked products is not valid.', 'mrm' );
			}
		}

		return '';
	}

	/**
	 * Whether a review row may run. Without Pro or with store reviews off it matches nobody and the sweep skips the segment.
	 *
	 * @param string $condition One of the `REVIEW_FILTERS`.
	 * @param string $filter_name The row's field.
	 * @param array  $values The picked stars or product ids.
	 * @param array  $full_filter The whole row.
	 * @return bool
	 * @since 1.33.0
	 */
	private function review_row_runs( $condition, $filter_name, array $values, array $full_filter ) {
		if ( ! self::reviewFiltersAvailable() || ! self::store_reviews_on() ) {
			$this->segment_row_failed = true;

			return false;
		}

		return self::REVIEW_FILTERS[ $condition ] === $filter_name && '' === $this->review_row_problem( $condition, $values, $full_filter );
	}

	/**
	 * Contacts by how many approved product reviews they wrote (spec 0012, AC-4). A contact with none has 0.
	 *
	 * @param string $filter_name Field name. Only `review_count` is served.
	 * @param array  $filter_value Not used.
	 * @param array  $full_filter The whole row: number and timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_review_count( $filter_name, $filter_value, $full_filter = array() ) {
		$full_filter = (array) $full_filter;
		if ( ! $this->review_row_runs( 'wc_review_count', $filter_name, array(), $full_filter ) ) {
			return '';
		}

		$source = self::review_source( "'1'", $this->purchase_window( $full_filter, 'c.comment_date_gmt' ) );
		$test   = self::number_test( 'COUNT(*)', $full_filter, $full_filter['number_operator'] );
		// When 0 passes, everyone is in but those whose count fails: one read of the reviews, not two.
		return self::zero_passes( $full_filter )
			? 'c1.email NOT IN ( ' . self::review_emails( $source, "NOT ( {$test} )" ) . ' )'
			: 'c1.email IN ( ' . self::review_emails( $source, $test ) . ' )';
	}

	/**
	 * Contacts by the stars of their approved reviews (spec 0012, AC-5).
	 *
	 * @param string $filter_name Field name. Only `review_rating` is served.
	 * @param array  $filter_value Stars, 1 to 5.
	 * @param array  $full_filter The whole row: `operator` and the timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_review_rating( $filter_name, $filter_value, $full_filter = array() ) {
		global $wpdb;

		$values      = (array) $filter_value;
		$full_filter = (array) $full_filter;
		if ( ! $this->review_row_runs( 'wc_review_rating', $filter_name, $values, $full_filter ) ) {
			return '';
		}

		$stars = implode( ',', array_fill( 0, count( $values ), '%s' ) );
		$join  = $wpdb->prepare( "INNER JOIN {$wpdb->commentmeta} AS m ON m.comment_id = c.comment_ID AND m.meta_key = 'rating' AND m.meta_value IN ( {$stars} )", array_values( $values ) ); // phpcs:ignore WordPress.DB
		$list  = self::review_emails( self::review_source( "'1'", $this->purchase_window( $full_filter, 'c.comment_date_gmt' ), $join ) );

		return self::email_lists_match( array( $list ), $full_filter['operator'], false );
	}

	/**
	 * Contacts by the products they reviewed (spec 0012, AC-6).
	 *
	 * @param string $filter_name Field name. Only `reviewed_products` is served.
	 * @param array  $filter_value Product or variation ids.
	 * @param array  $full_filter The whole row: `operator` and the timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_reviewed_product( $filter_name, $filter_value, $full_filter = array() ) {
		$values      = (array) $filter_value;
		$full_filter = (array) $full_filter;
		if ( ! $this->review_row_runs( 'wc_reviewed_product', $filter_name, $values, $full_filter ) ) {
			return '';
		}

		$ids    = self::review_product_ids( $values );
		$map    = self::review_translations();
		$window = $this->purchase_window( $full_filter, 'c.comment_date_gmt' );
		// One list for each product when all are asked for, else one list for them together.
		$lists = array();
		foreach ( 'all' === $full_filter['operator'] ? array_chunk( $ids, 1 ) : array( $ids ) as $group ) {
			$posts   = implode( ',', array_merge( $group, array_keys( array_intersect( $map, $group ) ) ) );
			$lists[] = self::review_emails( self::review_source( "'1'", " AND c.comment_post_ID IN ( {$posts} ){$window}" ) );
		}

		return self::email_lists_match( $lists, $full_filter['operator'], false );
	}

	/**
	 * Contacts with a counted order, placed between `days` and `days_to` days ago, holding a product
	 * they have not reviewed (spec 0012, AC-7 and AC-8).
	 *
	 * @param string $filter_name Field name. Only `bought_not_reviewed` is served.
	 * @param array  $filter_value Product ids, or none for any product.
	 * @param array  $full_filter The whole row: `days` and `days_to`.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_bought_not_reviewed( $filter_name, $filter_value, $full_filter = array() ) {
		global $wpdb;

		$values      = array_values( array_filter( (array) $filter_value, 'strlen' ) );
		$full_filter = (array) $full_filter;
		if ( ! $this->review_row_runs( 'wc_bought_not_reviewed', $filter_name, $values, $full_filter ) || ! $this->order_index_ready() ) {
			return '';
		}

		$orders = $wpdb->prefix . WCOrderIndexSchema::$table_name;
		$lines  = $wpdb->prefix . WCOrderIndexSchema::$lines_table_name;
		// Both cutoffs are worked out here, so the key on the order date reads only the window's orders.
		$window  = $wpdb->prepare( 'o.created_gmt >= %s AND o.created_gmt <= %s', gmdate( 'Y-m-d H:i:s', time() - (int) $full_filter['days_to'] * DAY_IN_SECONDS ), gmdate( 'Y-m-d H:i:s', time() - (int) $full_filter['days'] * DAY_IN_SECONDS ) );
		$picked  = $values ? ' AND l.product_id IN ( ' . implode( ',', self::review_product_ids( $values ) ) . ' )' : '';
		$collate = self::collate_to( $wpdb->comments, 'comment_author_email', $orders, 'billing_email' );
		// What was bought is cut down to one row for each email pair and product before reviews are joined.
		$bought   = "SELECT DISTINCT o.billing_email, o.account_email, l.product_id FROM `{$orders}` AS o INNER JOIN `{$lines}` AS l ON l.order_id = o.order_id AND l.line_type = 'product' " . self::reviewable_join() . " WHERE {$window} AND " . CountedStatuses::sql( 'o' ) . $picked;
		$reviewed = "SELECT r.email{$collate} AS email, r.product_id FROM ( " . self::review_source( "'1', '0'", '', '', true ) . ' ) AS r';
		$open     = "SELECT DISTINCT x.billing_email, x.account_email FROM ( {$bought} ) AS x
			LEFT JOIN ( {$reviewed} ) AS b ON b.email = x.billing_email AND b.product_id = x.product_id
			LEFT JOIN ( {$reviewed} ) AS a ON a.email = x.account_email AND a.product_id = x.product_id
			WHERE b.product_id IS NULL AND a.product_id IS NULL";
		$collate  = self::collate_to( $orders, 'billing_email', $wpdb->prefix . 'mint_contacts', 'email' );

		// Both emails of an order count. They are split here so the joins above run once.
		return "c1.email IN ( SELECT IF( s.n = 1, y.billing_email, y.account_email ){$collate} FROM ( {$open} ) AS y CROSS JOIN ( SELECT 1 AS n UNION ALL SELECT 2 ) AS s )";
	}

	/**
	 * Whether the AI segment builder box is offered (spec 0021): the installed Pro carries it and its licence is active.
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	public static function aiBuilderAvailable() {
		$pro = 'MailMintPro\\Mint\\Internal\\Admin\\Segmentation\\FilterSegmentContacts';

		return class_exists( $pro ) && method_exists( $pro, 'supports_ai_segment_builder' ) && $pro::supports_ai_segment_builder() && \MRM\Common\MrmCommon::is_mailmint_pro_license_active();
	}

	/**
	 * Whether browsing rows run: the installed Pro must say it records browsing.
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	public static function browseFiltersAvailable() {
		$pro = 'MailMintPro\\Mint\\Internal\\Admin\\Segmentation\\FilterSegmentContacts';

		return class_exists( $pro ) && method_exists( $pro, 'supports_browse_filters' ) && $pro::supports_browse_filters() && self::purchaseTimeframeAvailable();
	}

	/**
	 * What is wrong with a browsing row.
	 *
	 * @param string $condition One of the `BROWSE_FILTERS`.
	 * @param array  $values Picked product or category ids.
	 * @param array  $settings The row's keys.
	 * @return string The problem, or empty when the row is fine.
	 * @since 1.33.0
	 */
	private function browse_row_problem( $condition, array $values, array $settings ) {
		if ( 'wc_viewed_category' === $condition ) {
			return $this->category_row_problem( $values, $settings, __( 'Viewed Category', 'mrm' ) );
		}

		if ( 'wc_viewed_product_count' === $condition ) {
			return $this->number_row_problem( $condition, $values, $settings );
		}

		if ( 'visited_page' === $condition ) {
			$operator = isset( $settings['operator'] ) ? $settings['operator'] : '';
			if ( ! in_array( $operator, array( 'contains', 'is' ), true ) ) {
				return __( 'Visited Page URL: pick "contains" or "is".', 'mrm' );
			}
			if ( '' === self::page_value( isset( $values[0] ) ? $values[0] : '', $operator ) ) {
				return __( 'Visited Page URL: enter an address of up to 500 characters.', 'mrm' );
			}

			return null === $this->purchase_window( $settings ) ? __( 'Visited Page URL: check the time range. The number must be a whole number from 1 to 3650, each date must be a real date, and the end date cannot be before the start date.', 'mrm' ) : '';
		}

		if ( 'wc_added_not_bought' === $condition ) {
			$problem = $this->purchase_row_problem( $values, $settings, array( 'label' => __( 'Added to Cart, Not Bought', 'mrm' ) ) );
			if ( '' !== $problem ) {
				return $problem;
			}
			$days = isset( $settings['days'] ) && is_scalar( $settings['days'] ) && ctype_digit( (string) $settings['days'] ) ? (int) $settings['days'] : 0;

			return $days >= 1 && $days <= 365 ? '' : __( 'Added to Cart, Not Bought: enter a whole number of days from 1 to 365.', 'mrm' );
		}

		return $this->purchase_row_problem(
			$values,
			$settings,
			array(
				'label' => __( 'Viewed Product', 'mrm' ),
				'one'   => __( 'product', 'mrm' ),
				'many'  => __( 'products', 'mrm' ),
			)
		);
	}

	/**
	 * The test every browsing condition shares, on the events alias `l`: identified views in a time
	 * range. `contact_id IS NOT NULL` keeps one anonymous visit from emptying a NOT IN list.
	 *
	 * Pro creates the table and says so in an option; without it no browsing row can run.
	 *
	 * @param string $filter_name Field name.
	 * @param string $condition One of the `BROWSE_FILTERS`.
	 * @param array  $values Picked ids.
	 * @param array  $full_filter The whole row.
	 * @return string SQL that starts with `FROM`, or empty when the row cannot run.
	 * @since 1.33.0
	 */
	private function browse_source( $filter_name, $condition, array $values, array $full_filter ) {
		global $wpdb;

		if ( ! self::browseFiltersAvailable() || 'yes' !== get_option( 'mint_pro_browse_table_ready' ) ) {
			$this->segment_row_failed = true;

			return '';
		}

		if ( self::BROWSE_FILTERS[ $condition ] !== $filter_name || '' !== $this->browse_row_problem( $condition, $values, $full_filter ) ) {
			return '';
		}

		$table = $wpdb->prefix . 'mint_browse_events';

		return "FROM `{$table}` AS l WHERE l.type IN ( 'product_view', 'page_view' ) AND l.contact_id IS NOT NULL" . $this->purchase_window( $full_filter, 'l.created_gmt' );
	}

	/**
	 * Contacts who added a picked product at least N days ago and have not ordered it since.
	 *
	 * @param string $filter_name Field name. Only `added_not_bought` is served.
	 * @param array  $filter_value Product or variation ids.
	 * @param array  $full_filter The whole row: `operator` and `days`.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_added_not_bought( $filter_name, $filter_value, $full_filter = array() ) {
		global $wpdb;

		// A half built order index would call a buyer "not bought", so the row cannot run until it is complete.
		if ( ! self::browseFiltersAvailable() || 'yes' !== get_option( 'mint_pro_browse_table_ready' ) || ! OrderIndexBuilder::is_complete() ) {
			$this->segment_row_failed = true;

			return '';
		}

		$values      = (array) $filter_value;
		$full_filter = (array) $full_filter;
		if ( 'added_not_bought' !== $filter_name || '' !== $this->browse_row_problem( 'wc_added_not_bought', $values, $full_filter ) ) {
			return '';
		}

		$events   = $wpdb->prefix . 'mint_browse_events';
		$contacts = $wpdb->prefix . ContactSchema::$table_name;
		$orders   = $wpdb->prefix . WCOrderIndexSchema::$table_name;
		$lines    = $wpdb->prefix . WCOrderIndexSchema::$lines_table_name;
		$cutoff   = gmdate( 'Y-m-d H:i:s', time() - (int) $full_filter['days'] * DAY_IN_SECONDS );

		$each = array();
		foreach ( $this->product_tests( $values ) as $test ) {
			// The newest old enough add and the newest purchase, each worked out once. An add with no
			// later order exists exactly when the newest add has none.
			$added  = "SELECT l.contact_id, MAX(l.created_gmt) AS added FROM `{$events}` AS l WHERE l.type = 'add_to_cart' AND l.contact_id IS NOT NULL AND "
				. $wpdb->prepare( 'l.created_gmt <= %s', $cutoff ) . " AND {$test} GROUP BY l.contact_id";
			$orders_of = array();
			foreach ( array( 'billing_email', 'account_email' ) as $column ) {
				$orders_of[] = "SELECT o.{$column} AS email, o.created_gmt FROM `{$lines}` AS l INNER JOIN `{$orders}` AS o ON o.order_id = l.order_id WHERE l.line_type = 'product' AND {$test} AND " . CountedStatuses::sql( 'o' );
			}
			$bought = 'SELECT b.email, MAX(b.created_gmt) AS bought FROM ( ' . implode( ' UNION ALL ', $orders_of ) . " ) AS b WHERE b.email <> '' GROUP BY b.email";

			$each[] = "c1.id IN ( SELECT a.contact_id FROM ( {$added} ) AS a INNER JOIN `{$contacts}` AS c ON c.id = a.contact_id LEFT JOIN ( {$bought} ) AS p ON p.email = c.email WHERE p.bought IS NULL OR p.bought < a.added )";
		}

		if ( 'all' === $full_filter['operator'] ) {
			return implode( ' AND ', $each );
		}

		$any = '( ' . implode( ' OR ', $each ) . ' )';

		return 'none' === $full_filter['operator'] ? "NOT {$any}" : $any;
	}

	/**
	 * A typed address in the form addresses are stored in: the path, decoded, with no query,
	 * fragment or trailing slash. `contains` keeps a bare fragment such as "pric".
	 *
	 * @param mixed  $value As typed.
	 * @param string $operator `contains` or `is`.
	 * @return string Empty when there is nothing to look for.
	 * @since 1.33.0
	 */
	private static function page_value( $value, $operator ) {
		$value = is_string( $value ) ? trim( $value ) : '';
		if ( false !== strpos( $value, '://' ) ) {
			$path  = wp_parse_url( $value, PHP_URL_PATH );
			$value = $path ? $path : '/';
		}

		$value = rawurldecode( (string) strtok( $value, '?#' ) );
		$value = '/' === $value ? $value : rtrim( $value, '/' );
		if ( '' !== $value && 'is' === $operator && '/' !== $value[0] ) {
			$value = '/' . $value;
		}

		return mb_strlen( $value ) > 500 ? '' : $value;
	}

	/**
	 * Contacts who opened a page with the typed address.
	 *
	 * @param string $filter_name Field name. Only `visited_page` is served.
	 * @param array  $filter_value The typed address.
	 * @param array  $full_filter The whole row: `operator` and the timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function visited_page( $filter_name, $filter_value, $full_filter = array() ) {
		global $wpdb;

		$values = (array) $filter_value;
		$from   = $this->browse_source( $filter_name, 'visited_page', $values, (array) $full_filter );
		if ( '' === $from ) {
			return '';
		}

		$value = self::page_value( $values[0], $full_filter['operator'] );
		// shortcut: "contains" reads every view in range; add a search index if a store ever finds it slow.
		$test = 'is' === $full_filter['operator']
			? $wpdb->prepare( 'l.url_hash = %s', md5( $value ) )
			: $wpdb->prepare( 'l.url LIKE %s', '%' . $wpdb->esc_like( $value ) . '%' );

		return "c1.id IN ( SELECT l.contact_id {$from} AND {$test} )";
	}

	/**
	 * Join the tests of each pick with the row's match type.
	 *
	 * @param string   $from The shared query, from `browse_source()`.
	 * @param string[] $tests One prepared test per pick.
	 * @param string   $operator `any`, `all` or `none`.
	 * @return string
	 * @since 1.33.0
	 */
	private static function browse_match( $from, array $tests, $operator ) {
		if ( 'all' === $operator ) {
			$each = array();
			foreach ( $tests as $test ) {
				$each[] = "c1.id IN ( SELECT l.contact_id {$from} AND {$test} )";
			}

			return implode( ' AND ', $each );
		}

		$any = implode( ' OR ', $tests );

		return 'c1.id ' . ( 'none' === $operator ? 'NOT IN' : 'IN' ) . " ( SELECT l.contact_id {$from} AND ( {$any} ) )";
	}

	/**
	 * Contacts who looked at the picked products. A view holds the parent product.
	 *
	 * @param string $filter_name Field name. Only `viewed_products` is served.
	 * @param array  $filter_value Product ids.
	 * @param array  $full_filter The whole row: `operator` and the timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_viewed_product( $filter_name, $filter_value, $full_filter = array() ) {
		$values = (array) $filter_value;
		$from   = $this->browse_source( $filter_name, 'wc_viewed_product', $values, (array) $full_filter );

		return '' === $from ? '' : self::browse_match( $from, $this->view_tests( $values ), $full_filter['operator'] );
	}

	/**
	 * One test per picked product on a view row, which holds the parent product.
	 *
	 * @param array $ids Product ids.
	 * @return string[]
	 * @since 1.33.0
	 */
	private function view_tests( array $ids ) {
		global $wpdb;

		$tests = array();
		foreach ( array_values( array_unique( array_map( 'absint', $ids ) ) ) as $id ) {
			$tests[] = $wpdb->prepare( 'l.product_id = %d', WPMLHelper::default_lang_post_id( $id, 'product' ) );
		}

		return $tests;
	}

	/**
	 * Contacts who opened a picked category's page, or a product in it. Subcategories included.
	 *
	 * @param string $filter_name Field name. Only `viewed_categories` is served.
	 * @param array  $filter_value Category ids.
	 * @param array  $full_filter The whole row: `operator` and the timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_viewed_category( $filter_name, $filter_value, $full_filter = array() ) {
		$values = (array) $filter_value;
		$from   = $this->browse_source( $filter_name, 'wc_viewed_category', $values, (array) $full_filter );
		if ( '' === $from ) {
			return '';
		}

		$picks = array();
		foreach ( $this->term_groups( $values, 'product_cat' ) as $terms ) {
			if ( ! $terms ) {
				$picks[] = "SELECT l.contact_id {$from} AND 1 = 0";
				continue;
			}
			// The ids go into the query as they are, and each half names its type, so each uses its own
			// index. With a sub query or one OR, MySQL's plan swung from under 1 s to 9 s on the same data.
			$products = get_objects_in_term( $terms, 'product_cat' );
			$products = is_array( $products ) && $products ? implode( ', ', array_map( 'intval', $products ) ) : '0';
			$picks[]  = "SELECT l.contact_id {$from} AND l.type = 'product_view' AND l.product_id IN ( {$products} )"
				. " UNION ALL SELECT l.contact_id {$from} AND l.type = 'page_view' AND l.term_id IN ( " . implode( ', ', array_map( 'intval', $terms ) ) . ' )';
		}

		$list = static function ( $select ) {
			return "( SELECT v.contact_id FROM ( {$select} ) AS v )";
		};

		if ( 'all' === $full_filter['operator'] ) {
			$each = array();
			foreach ( $picks as $pick ) {
				$each[] = 'c1.id IN ' . $list( $pick );
			}

			return implode( ' AND ', $each );
		}

		// One list for all picks, so "none of" reads it once.
		return 'c1.id ' . ( 'none' === $full_filter['operator'] ? 'NOT IN ' : 'IN ' ) . $list( implode( ' UNION ALL ', $picks ) );
	}

	/**
	 * Contacts whose number of views of the picked products passes the comparison. None counts as 0.
	 *
	 * @param string $filter_name Field name. Only `viewed_product_count` is served.
	 * @param array  $filter_value Product ids.
	 * @param array  $full_filter The whole row: number and timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_viewed_product_count( $filter_name, $filter_value, $full_filter = array() ) {
		$values = (array) $filter_value;
		$from   = $this->browse_source( $filter_name, 'wc_viewed_product_count', $values, (array) $full_filter );
		if ( '' === $from ) {
			return '';
		}

		$views = $from . ' AND ( ' . implode( ' OR ', $this->view_tests( $values ) ) . ' )';
		// HAVING, so the counts are worked out once and not once per contact.
		$passing = "c1.id IN ( SELECT l.contact_id {$views} GROUP BY l.contact_id HAVING " . self::number_test( 'COUNT(*)', (array) $full_filter, $full_filter['number_operator'] ) . ' )';

		return self::zero_passes( (array) $full_filter ) ? "( {$passing} OR c1.id NOT IN ( SELECT l.contact_id {$views} ) )" : $passing;
	}

	/**
	 * Whether abandoned cart rows run: the installed Pro must say it knows them.
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	public static function cartFiltersAvailable() {
		$pro = 'MailMintPro\\Mint\\Internal\\Admin\\Segmentation\\FilterSegmentContacts';

		return class_exists( $pro ) && method_exists( $pro, 'supports_cart_filters' ) && $pro::supports_cart_filters() && self::purchaseTimeframeAvailable();
	}

	/**
	 * What is wrong with an abandoned cart row.
	 *
	 * @param string $condition One of the `CART_FILTERS`.
	 * @param array  $values The picked statuses, products or categories.
	 * @param array  $settings The row's keys.
	 * @return string The problem, or empty when the row is fine.
	 * @since 1.33.0
	 */
	private function cart_row_problem( $condition, array $values, array $settings ) {
		$labels = array(
			'wc_has_abandoned_cart' => __( 'Has Abandoned Cart', 'mrm' ),
			'wc_cart_status'        => __( 'Cart Status', 'mrm' ),
			'wc_cart_value'         => __( 'Cart Value', 'mrm' ),
			'wc_cart_count'         => __( 'Number of Carts', 'mrm' ),
			'wc_cart_product'       => __( 'Cart Contains Product', 'mrm' ),
			'wc_cart_category'      => __( 'Cart Contains Category', 'mrm' ),
		);
		$label  = $labels[ $condition ];

		if ( 'wc_has_abandoned_cart' === $condition ) {
			if ( ! isset( $settings['operator'] ) || ! in_array( $settings['operator'], array( 'is_exist', 'is_not_exist' ), true ) ) {
				return __( 'Has Abandoned Cart: pick whether the contact has an abandoned cart or not.', 'mrm' );
			}
		} elseif ( 'wc_cart_status' === $condition ) {
			if ( ! isset( $settings['operator'] ) || ! in_array( $settings['operator'], array( 'any', 'none' ), true ) ) {
				return __( 'Cart Status: pick "any of" or "none of".', 'mrm' );
			}
			if ( ! self::are_cart_statuses( $values ) ) {
				return __( 'Cart Status: pick at least one status.', 'mrm' );
			}
		} elseif ( 'wc_cart_product' === $condition || 'wc_cart_category' === $condition ) {
			$problem = 'wc_cart_category' === $condition
				? $this->category_row_problem( $values, $settings, $label )
				: $this->purchase_row_problem(
					$values,
					$settings,
					array(
						'label' => $label,
						'one'   => __( 'product', 'mrm' ),
						'many'  => __( 'products', 'mrm' ),
					)
				);
			if ( '' !== $problem ) {
				return $problem;
			}
			if ( ! self::are_cart_statuses( isset( $settings['statuses'] ) ? $settings['statuses'] : null ) ) {
				/* translators: %s: the field's label. */
				return sprintf( __( '%s: pick at least one cart status.', 'mrm' ), $label );
			}
		} else {
			$operator = isset( $settings['number_operator'] ) ? $settings['number_operator'] : '';
			if ( ! in_array( $operator, self::NUMBER_OPERATORS, true ) ) {
				/* translators: %s: the field's label. */
				return sprintf( __( '%s: pick how to compare the number.', 'mrm' ), $label );
			}

			$is_amount = 'wc_cart_value' === $condition;
			$number    = self::row_number( isset( $settings['number'] ) ? $settings['number'] : null, $is_amount );
			$end       = 'between_numbers' === $operator ? self::row_number( isset( $settings['number_end'] ) ? $settings['number_end'] : null, $is_amount ) : 0;
			if ( null === $number || null === $end ) {
				return $is_amount
					/* translators: %s: the field's label. */
					? sprintf( __( '%s: enter an amount from 0 to 1,000,000 with at most 2 decimals.', 'mrm' ), $label )
					/* translators: %s: the field's label. */
					: sprintf( __( '%s: enter a whole number from 0 to 1,000,000.', 'mrm' ), $label );
			}
			if ( 'between_numbers' === $operator && $end < $number ) {
				/* translators: %s: the field's label. */
				return sprintf( __( '%s: the second number cannot be smaller than the first.', 'mrm' ), $label );
			}
			if ( ! self::are_cart_statuses( isset( $settings['statuses'] ) ? $settings['statuses'] : null ) ) {
				/* translators: %s: the field's label. */
				return sprintf( __( '%s: pick at least one cart status.', 'mrm' ), $label );
			}
		}

		/* translators: %s: the field's label. */
		return null === $this->purchase_window( $settings ) ? sprintf( __( '%s: check the time range. The number must be a whole number from 1 to 3650, each date must be a real date, and the end date cannot be before the start date.', 'mrm' ), $label ) : '';
	}

	/**
	 * Whether the value is a list of at least one cart status and nothing else.
	 *
	 * @param mixed $statuses As sent.
	 * @return bool
	 * @since 1.33.0
	 */
	private static function are_cart_statuses( $statuses ) {
		if ( ! is_array( $statuses ) || ! $statuses ) {
			return false;
		}

		foreach ( $statuses as $status ) {
			if ( ! in_array( $status, self::CART_STATUSES, true ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The test every cart condition shares, on the carts alias `a`: the picked statuses, a time range,
	 * and an email. A cart is the contact's by its email; `a.email <> ''` also drops NULL, which would
	 * otherwise make a NOT IN match nobody.
	 *
	 * @param string $filter_name Field name.
	 * @param string $condition One of the `CART_FILTERS`.
	 * @param array  $values The picked statuses of a cart status row.
	 * @param array  $full_filter The whole row.
	 * @param array  $statuses The cart statuses to look at.
	 * @param bool   $lines True to join the cart lines as `l`.
	 * @return string SQL that starts with `FROM`, or empty when the row cannot run.
	 * @since 1.33.0
	 */
	private function cart_source( $filter_name, $condition, array $values, array $full_filter, $statuses, $lines = false ) {
		global $wpdb;

		if ( self::CART_FILTERS[ $condition ] !== $filter_name || ! self::cartFiltersAvailable() || '' !== $this->cart_row_problem( $condition, $values, $full_filter ) ) {
			return '';
		}

		$carts = $wpdb->prefix . AbandonedCartSchema::$table_name;
		$in    = $wpdb->prepare( implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ), array_values( $statuses ) ); // phpcs:ignore WordPress.DB.PreparedSQL

		$join  = $lines ? " INNER JOIN `{$wpdb->prefix}" . AbandonedCartLinesSchema::$table_name . '` AS l ON l.cart_id = a.id' : '';

		return "FROM `{$carts}` AS a{$join} WHERE a.status IN ( {$in} ) AND a.email <> ''" . $this->purchase_window( $full_filter, 'a.created_at', true );
	}

	/**
	 * Contacts with (or without) a cart that is abandoned now.
	 *
	 * @param string $filter_name Field name. Only `has_abandoned_cart` is served.
	 * @param array  $filter_value Unused: the row picks nothing.
	 * @param array  $full_filter The whole row: `operator` and the timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_has_abandoned_cart( $filter_name, $filter_value, $full_filter = array() ) {
		$from = $this->cart_source( $filter_name, 'wc_has_abandoned_cart', array(), (array) $full_filter, array( 'abandoned' ) );

		return '' === $from ? '' : 'c1.email ' . ( 'is_not_exist' === $full_filter['operator'] ? 'NOT IN' : 'IN' ) . " ( SELECT a.email {$from} )";
	}

	/**
	 * Contacts with (or without) a cart in one of the picked statuses.
	 *
	 * @param string $filter_name Field name. Only `cart_status` is served.
	 * @param array  $filter_value Cart statuses.
	 * @param array  $full_filter The whole row: `operator` and the timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_cart_status( $filter_name, $filter_value, $full_filter = array() ) {
		$values = (array) $filter_value;
		$from   = $this->cart_source( $filter_name, 'wc_cart_status', $values, (array) $full_filter, $values );

		return '' === $from ? '' : 'c1.email ' . ( 'none' === $full_filter['operator'] ? 'NOT IN' : 'IN' ) . " ( SELECT a.email {$from} )";
	}

	/**
	 * Contacts with one cart whose total passes the comparison. "Does not equal" means no cart equals
	 * the amount, so it keeps contacts with no cart (as a single order value does).
	 *
	 * @param string $filter_name Field name. Only `cart_value` is served.
	 * @param array  $filter_value Unused: the row picks nothing.
	 * @param array  $full_filter The whole row: number, status and timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_cart_value( $filter_name, $filter_value, $full_filter = array() ) {
		$statuses = isset( $full_filter['statuses'] ) ? (array) $full_filter['statuses'] : array();
		$from     = $this->cart_source( $filter_name, 'wc_cart_value', array(), (array) $full_filter, $statuses );
		if ( '' === $from ) {
			return '';
		}

		$operator = $full_filter['number_operator'];
		$negate   = 'does_not_equal' === $operator;
		$test     = self::number_test( 'CAST( a.total AS DECIMAL(12,2) )', $full_filter, $negate ? 'equal' : $operator );

		return 'c1.email ' . ( $negate ? 'NOT IN' : 'IN' ) . " ( SELECT a.email {$from} AND {$test} )";
	}

	/**
	 * Contacts whose number of carts passes the comparison. A contact with no matching cart has 0.
	 *
	 * @param string $filter_name Field name. Only `cart_count` is served.
	 * @param array  $filter_value Unused: the row picks nothing.
	 * @param array  $full_filter The whole row: number, status and timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_cart_count( $filter_name, $filter_value, $full_filter = array() ) {
		$statuses = isset( $full_filter['statuses'] ) ? (array) $full_filter['statuses'] : array();
		$from     = $this->cart_source( $filter_name, 'wc_cart_count', array(), (array) $full_filter, $statuses );
		if ( '' === $from ) {
			return '';
		}

		$counts  = "SELECT a.email, COUNT(*) AS n {$from} GROUP BY a.email";
		$passing = 'c1.email IN ( SELECT c.email FROM ( ' . $counts . ' ) AS c WHERE ' . self::number_test( 'c.n', $full_filter, $full_filter['number_operator'] ) . ' )';

		return self::zero_passes( $full_filter ) ? "( {$passing} OR c1.email NOT IN ( SELECT a.email {$from} ) )" : $passing;
	}

	/**
	 * Contacts with (or without) a cart that holds the picked products.
	 *
	 * @param string $filter_name Field name. Only `cart_products` is served.
	 * @param array  $filter_value Product or variation ids.
	 * @param array  $full_filter The whole row: `operator`, `statuses` and the timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_cart_product( $filter_name, $filter_value, $full_filter = array() ) {
		return $this->cart_lines_match( $filter_name, 'wc_cart_product', (array) $filter_value, (array) $full_filter );
	}

	/**
	 * Contacts with (or without) a cart that holds a product of the picked categories.
	 *
	 * @param string $filter_name Field name. Only `cart_categories` is served.
	 * @param array  $filter_value Category ids.
	 * @param array  $full_filter The whole row: `operator`, `statuses` and the timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_cart_category( $filter_name, $filter_value, $full_filter = array() ) {
		return $this->cart_lines_match( $filter_name, 'wc_cart_category', (array) $filter_value, (array) $full_filter );
	}

	/**
	 * A product or category cart row, with its match type.
	 *
	 * Until every cart has its lines the row cannot run, and it says so, so that a segment using it
	 * is skipped by the membership sweep instead of seeing everybody leave.
	 *
	 * @param string $filter_name Field name.
	 * @param string $condition `wc_cart_product` or `wc_cart_category`.
	 * @param array  $values Picked ids.
	 * @param array  $full_filter The whole row.
	 * @return string SQL, or empty.
	 * @since 1.33.0
	 */
	private function cart_lines_match( $filter_name, $condition, array $values, array $full_filter ) {
		if ( ! CartLinesFill::is_ready() ) {
			$this->segment_row_failed = true;

			return '';
		}

		$statuses = isset( $full_filter['statuses'] ) ? (array) $full_filter['statuses'] : array();
		$from     = $this->cart_source( $filter_name, $condition, $values, $full_filter, $statuses, true );
		if ( '' === $from ) {
			return '';
		}

		$tests = 'wc_cart_category' === $condition ? $this->term_tests( $values, 'product_cat' ) : $this->product_tests( $values );

		if ( 'all' === $full_filter['operator'] ) {
			// Every pick must be in a cart, not necessarily the same one.
			$each = array();
			foreach ( $tests as $test ) {
				$each[] = "c1.email IN ( SELECT a.email {$from} AND {$test} )";
			}

			return implode( ' AND ', $each );
		}

		$any = implode( ' OR ', $tests );

		return 'c1.email ' . ( 'none' === $full_filter['operator'] ? 'NOT IN' : 'IN' ) . " ( SELECT a.email {$from} AND ( {$any} ) )";
	}

	/**
	 * The time range of a purchase or cart condition, as a test on one date column.
	 *
	 * The boundary is worked out here, because the database clock may not match the column's.
	 *
	 * @param array  $filter The whole row.
	 * @param string $column The column tested. Never user input.
	 * @param bool   $site_time True when the column is in site time (carts), false for GMT (orders).
	 * @return string|null Prepared SQL that starts with " AND", empty for all time, null when the range is not valid.
	 * @since 1.33.0
	 */
	private function purchase_window( array $filter, $column = 'o.created_gmt', $site_time = false ) {
		global $wpdb;

		$timeframe = isset( $filter['timeframe'] ) && '' !== $filter['timeframe'] ? $filter['timeframe'] : 'all_time';
		if ( ! is_string( $timeframe ) ) {
			return null;
		}

		if ( 'all_time' === $timeframe ) {
			return '';
		}

		if ( 'in_the_last' === $timeframe ) {
			$raw   = isset( $filter['timeframe_value'] ) ? $filter['timeframe_value'] : '';
			$value = is_scalar( $raw ) && ctype_digit( (string) $raw ) ? (int) $raw : 0;
			$unit  = isset( $filter['timeframe_unit'] ) ? $filter['timeframe_unit'] : '';
			if ( $value < 1 || $value > 3650 || ! in_array( $unit, array( 'days', 'weeks', 'months' ), true ) ) {
				return null;
			}

			$since = gmdate( 'Y-m-d H:i:s', strtotime( "-{$value} {$unit}" ) );

			return $wpdb->prepare( " AND {$column} >= %s", $site_time ? get_date_from_gmt( $since ) : $since ); // phpcs:ignore WordPress.DB.PreparedSQL
		}

		// Dates are whole days in site time: the start of the first day, the end of the last.
		$start = $this->purchase_day( isset( $filter['timeframe_value'] ) ? $filter['timeframe_value'] : '', '00:00:00', $site_time );
		$end   = $this->purchase_day( isset( $filter['timeframe_value'] ) ? $filter['timeframe_value'] : '', '23:59:59', $site_time );

		if ( 'before' === $timeframe && $start ) {
			return $wpdb->prepare( " AND {$column} < %s", $start ); // phpcs:ignore WordPress.DB.PreparedSQL
		}

		if ( 'after' === $timeframe && $end ) {
			return $wpdb->prepare( " AND {$column} > %s", $end ); // phpcs:ignore WordPress.DB.PreparedSQL
		}

		if ( 'between' === $timeframe && $start ) {
			$end = $this->purchase_day( isset( $filter['timeframe_value_end'] ) ? $filter['timeframe_value_end'] : '', '23:59:59', $site_time );

			return $end && $end > $start ? $wpdb->prepare( " AND {$column} BETWEEN %s AND %s", $start, $end ) : null; // phpcs:ignore WordPress.DB.PreparedSQL
		}

		return null;
	}

	/**
	 * Turn a day picked in the builder into a GMT moment, or keep it in site time.
	 *
	 * @param mixed  $day A `Y-m-d` date in site time.
	 * @param string $time The time of day, `H:i:s`.
	 * @param bool   $site_time True to leave the moment in site time.
	 * @return string `Y-m-d H:i:s`, or empty when the day is not a real date.
	 * @since 1.33.0
	 */
	private function purchase_day( $day, $time, $site_time = false ) {
		$parts = is_string( $day ) && preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $day, $m ) ? $m : array();

		return $parts && checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ? ( $site_time ? "{$day} {$time}" : get_gmt_from_date( "{$day} {$time}" ) ) : '';
	}

	private function purchased_tags( $values, $operator ) {
		global $wpdb;
		$wc_customers_table = $wpdb->prefix . 'mint_wc_customers';

		$json_clauses = array();
		foreach ( $values as $value ) {
			$json_clauses[] = $wpdb->prepare( "{$operator}(t2.purchased_products_tags, %s)", wp_json_encode( absint( $value ) ) ); // Rollup stores ids as JSON numbers; values arrive as strings.
		}

		$where_clause = implode( ' OR ', $json_clauses );

		return "c1.email IN (SELECT t2.email_address FROM {$wc_customers_table} AS t2 WHERE ({$where_clause})) ";
	}

	private function purchased_categories( $values, $operator ) {
		global $wpdb;
		$wc_customers_table = $wpdb->prefix . 'mint_wc_customers';

		$json_clauses = array();
		foreach ( $values as $value ) {
			$json_clauses[] = $wpdb->prepare( "{$operator}(t2.purchased_products_cats, %s)", wp_json_encode( absint( $value ) ) ); // Rollup stores ids as JSON numbers; values arrive as strings.
		}

		$where_clause = implode( ' OR ', $json_clauses );

		return "c1.email IN (SELECT t2.email_address FROM {$wc_customers_table} AS t2 WHERE ({$where_clause})) ";
	}

	private function edd_purchased_products( $values, $operator ) {
		global $wpdb;
		$edd_customers_table = $wpdb->prefix . 'mint_edd_customers';

		$json_clauses = array();
		foreach ( (array) $values as $value ) {
			$column         = ( false !== strpos( (string) $value, ':' ) ) ? 'purchased_price_ids' : 'purchased_downloads';
			$json_clauses[] = $wpdb->prepare( "{$operator}(t2.{$column}, %s)", wp_json_encode( (string) $value ) );
		}

		if ( empty( $json_clauses ) ) {
			return '';
		}

		$where_clause = implode( ' OR ', $json_clauses );
		return "c1.email IN (SELECT t2.email_address FROM {$edd_customers_table} AS t2 WHERE ({$where_clause})) ";
	}

	private function edd_purchased_categories( $values, $operator ) {
		global $wpdb;
		$edd_customers_table = $wpdb->prefix . 'mint_edd_customers';

		$json_clauses = array();
		foreach ( (array) $values as $value ) {
			$json_clauses[] = $wpdb->prepare( "{$operator}(t2.purchased_downloads_cats, %s)", wp_json_encode( $value ) );
		}

		if ( empty( $json_clauses ) ) {
			return '';
		}

		$where_clause = implode( ' OR ', $json_clauses );
		return "c1.email IN (SELECT t2.email_address FROM {$edd_customers_table} AS t2 WHERE ({$where_clause})) ";
	}

	private function edd_purchased_tags( $values, $operator ) {
		global $wpdb;
		$edd_customers_table = $wpdb->prefix . 'mint_edd_customers';

		$json_clauses = array();
		foreach ( (array) $values as $value ) {
			$json_clauses[] = $wpdb->prepare( "{$operator}(t2.purchased_downloads_tags, %s)", wp_json_encode( $value ) );
		}

		if ( empty( $json_clauses ) ) {
			return '';
		}

		$where_clause = implode( ' OR ', $json_clauses );
		return "c1.email IN (SELECT t2.email_address FROM {$edd_customers_table} AS t2 WHERE ({$where_clause})) ";
	}

	private function edd_total_order_count( $filter_value, $operator ) {
		global $wpdb;
		$edd_customers_table = $wpdb->prefix . 'mint_edd_customers';
		return $wpdb->prepare( "c1.email IN (SELECT t2.email_address FROM {$edd_customers_table} AS t2 WHERE t2.total_order_count {$operator} %d) ", $filter_value );
	}

	private function edd_total_order_value( $filter_value, $operator ) {
		global $wpdb;
		$edd_customers_table = $wpdb->prefix . 'mint_edd_customers';
		return $wpdb->prepare( "c1.email IN (SELECT t2.email_address FROM {$edd_customers_table} AS t2 WHERE t2.total_order_value {$operator} %s) ", $filter_value );
	}

	private function edd_average_order_value( $filter_value, $operator ) {
		global $wpdb;
		$edd_customers_table = $wpdb->prefix . 'mint_edd_customers';
		$decimal_precision   = function_exists( 'edd_currency_decimal_filter' ) ? (int) edd_currency_decimal_filter() : 2;
		return $wpdb->prepare( "c1.email IN (SELECT t2.email_address FROM {$edd_customers_table} AS t2 WHERE ROUND(t2.aov, %d) {$operator} %s) ", $decimal_precision, round( (float) $filter_value, $decimal_precision ) );
	}

	private function edd_first_order_date( $filter_value, $operator ) {
		global $wpdb;
		$edd_customers_table = $wpdb->prefix . 'mint_edd_customers';
		return $wpdb->prepare( "c1.email IN (SELECT t2.email_address FROM {$edd_customers_table} AS t2 WHERE DATE(t2.f_order_date) {$operator} %s) ", $filter_value );
	}

	private function edd_last_order_date( $filter_value, $operator ) {
		global $wpdb;
		$edd_customers_table = $wpdb->prefix . 'mint_edd_customers';
		return $wpdb->prepare( "c1.email IN (SELECT t2.email_address FROM {$edd_customers_table} AS t2 WHERE DATE(t2.l_order_date) {$operator} %s) ", $filter_value );
	}

	private function edd_first_order_date_between( $start_date, $end_date ) {
		global $wpdb;
		$edd_customers_table = $wpdb->prefix . 'mint_edd_customers';
		return $wpdb->prepare( "c1.email IN (SELECT t2.email_address FROM {$edd_customers_table} AS t2 WHERE DATE(t2.f_order_date) BETWEEN %s AND %s) ", $start_date, $end_date );
	}

	private function edd_last_order_date_between( $start_date, $end_date ) {
		global $wpdb;
		$edd_customers_table = $wpdb->prefix . 'mint_edd_customers';
		return $wpdb->prepare( "c1.email IN (SELECT t2.email_address FROM {$edd_customers_table} AS t2 WHERE DATE(t2.l_order_date) BETWEEN %s AND %s) ", $start_date, $end_date );
	}

	private function used_coupons( $values, $operator ) {
		global $wpdb;
		$wc_customers_table = $wpdb->prefix . 'mint_wc_customers';

		if ( ! is_array( $values ) ) {
			return '';
		}

		$json_clauses = array();
		foreach ( $values as $value ) {
			if ( ! empty( $value ) ) {
				if ( class_exists( 'WC_Coupon' ) ) {
					$coupon = new \WC_Coupon( $value );
					if ( $coupon && $coupon->get_id() ) {
						$json_clauses[] = $wpdb->prepare( "{$operator}(t2.used_coupons, %s)", wp_json_encode( $coupon->get_code() ) );
					}
				}
			}
		}

		if ( empty( $json_clauses ) ) {
			return '';
		}

		$where_clause = implode( ' OR ', $json_clauses );

		return "c1.email IN (SELECT t2.email_address FROM {$wc_customers_table} AS t2 WHERE ({$where_clause})) ";
	}

	// ========================================
	// Helper Methods
	// ========================================

	/**
	 * Build a contact meta sub-query for a custom field filter.
	 *
	 * The value is always bound through $wpdb->prepare(); pass it raw, never pre-quoted.
	 *
	 * @param string $filter_name Meta key.
	 * @param string $filter_value Raw value to compare against.
	 * @param string $operator SQL comparison operator.
	 * @param bool   $numeric Whether a numeric value should be compared as a number.
	 * @return string SQL snippet.
	 * @since 1.25.0
	 */
	private function get_meta_join_query( $filter_name, $filter_value, $operator, $numeric = false ) {
		global $wpdb;
		$contact_table      = $wpdb->prefix . ContactSchema::$table_name;
		$contact_meta_table = $wpdb->prefix . ContactMetaSchema::$table_name;

		if ( ! in_array( $operator, array( '=', '<>', '>', '<', '>=', '<=', 'LIKE', 'NOT LIKE', 'IN', 'NOT IN' ), true ) || ! is_scalar( $filter_value ) ) {
			return '1=0 ';
		}

		$placeholder = '%s';
		if ( $numeric && is_numeric( $filter_value ) ) {
			$placeholder  = '%f';
			$filter_value = (float) $filter_value;
		}

		if ( 'IN' === $operator || 'NOT IN' === $operator ) {
			$placeholder = "({$placeholder})";
		}

		$query  = $wpdb->prepare( 'c1.id IN (SELECT c4.id FROM %i AS c4 ', $contact_table );
		$query .= $wpdb->prepare( 'JOIN %i AS cm1 ', $contact_meta_table );
		$query .= 'ON c4.id = cm1.contact_id ';
		$query .= $wpdb->prepare( 'WHERE cm1.meta_key = %s ', $filter_name );
		$query .= $wpdb->prepare( "AND cm1.meta_value {$operator} {$placeholder}) ", $filter_value );

		return $query;
	}

	// ========================================
	// Email Engagement Filter Methods
	// ========================================

	private function build_timeframe_sql( array $filter, string $column = 'created_at' ): string {
		global $wpdb;

		$timeframe = isset( $filter['timeframe'] ) ? $filter['timeframe'] : '';

		if ( empty( $timeframe ) || 'all_time' === $timeframe ) {
			return '';
		}

		if ( 'in_the_last' === $timeframe ) {
			$value = intval( isset( $filter['timeframe_value'] ) ? $filter['timeframe_value'] : 0 );
			if ( $value <= 0 ) {
				return '';
			}
			$unit_map = array(
				'days'   => 'DAY',
				'weeks'  => 'WEEK',
				'months' => 'MONTH',
			);
			$raw_unit = isset( $filter['timeframe_unit'] ) ? $filter['timeframe_unit'] : '';
			$sql_unit = isset( $unit_map[ $raw_unit ] ) ? $unit_map[ $raw_unit ] : 'DAY';
			return $wpdb->prepare( " AND {$column} >= DATE_SUB(NOW(), INTERVAL %d {$sql_unit})", $value );
		}

		if ( 'before' === $timeframe ) {
			$date = isset( $filter['timeframe_value'] ) ? $filter['timeframe_value'] : '';
			return empty( $date ) ? '' : $wpdb->prepare( " AND {$column} < %s", $date );
		}

		if ( 'after' === $timeframe ) {
			$date = isset( $filter['timeframe_value'] ) ? $filter['timeframe_value'] : '';
			return empty( $date ) ? '' : $wpdb->prepare( " AND {$column} > %s", $date );
		}

		if ( 'between' === $timeframe ) {
			$start = isset( $filter['timeframe_value'] ) ? $filter['timeframe_value'] : '';
			$end   = isset( $filter['timeframe_value_end'] ) ? $filter['timeframe_value_end'] : '';
			return ( empty( $start ) || empty( $end ) ) ? '' : $wpdb->prepare( " AND {$column} BETWEEN %s AND %s", $start, $end );
		}

		return '';
	}

	private function get_frequency_operator( string $operator ): string {
		$map = array(
			'more_than' => '>',
			'less_than' => '<',
			'at_least'  => '>=',
			'at_most'   => '<=',
			'exactly'   => '=',
			'not_equal' => '!=',
		);
		return isset( $map[ $operator ] ) ? $map[ $operator ] : '>';
	}

	private function opened_campaign( string $filter_name, array $filter_value, array $filter = array() ): string {
		global $wpdb;

		$campaign_ids = array_filter( array_map( 'intval', $filter_value ), function( $v ) { return $v > 0; } );
		if ( empty( $campaign_ids ) ) {
			return '1=0';
		}

		$operator     = isset( $filter['operator'] ) ? $filter['operator'] : 'any';
		$placeholders = implode( ',', array_fill( 0, count( $campaign_ids ), '%d' ) );
		$be_table     = $wpdb->prefix . 'mint_broadcast_emails';
		$bm_table     = $wpdb->prefix . 'mint_broadcast_email_meta';

		if ( 'none' === $operator ) {
			return $wpdb->prepare(
				"c1.id NOT IN (
					SELECT DISTINCT be.contact_id
					FROM {$be_table} be
					INNER JOIN {$bm_table} bm ON be.id = bm.mint_email_id
					WHERE be.contact_id IS NOT NULL AND be.campaign_id IN ({$placeholders})
					  AND bm.meta_key = 'is_open' AND bm.meta_value = '1'
				)",
				...$campaign_ids
			);
		}

		if ( 'all' === $operator ) {
			$count = count( $campaign_ids );
			return $wpdb->prepare(
				"c1.id IN (
					SELECT be.contact_id
					FROM {$be_table} be
					INNER JOIN {$bm_table} bm ON be.id = bm.mint_email_id
					WHERE be.campaign_id IN ({$placeholders})
					  AND bm.meta_key = 'is_open' AND bm.meta_value = '1'
					GROUP BY be.contact_id
					HAVING COUNT(DISTINCT be.campaign_id) = %d
				)",
				...array_merge( $campaign_ids, array( $count ) )
			);
		}

		return $wpdb->prepare(
			"c1.id IN (
				SELECT DISTINCT be.contact_id
				FROM {$be_table} be
				INNER JOIN {$bm_table} bm ON be.id = bm.mint_email_id
				WHERE be.campaign_id IN ({$placeholders})
				  AND bm.meta_key = 'is_open' AND bm.meta_value = '1'
			)",
			...$campaign_ids
		);
	}

	private function not_opened_campaign( string $filter_name, array $filter_value, array $filter = array() ): string {
		global $wpdb;

		$campaign_ids = array_filter( array_map( 'intval', $filter_value ), function( $v ) { return $v > 0; } );
		if ( empty( $campaign_ids ) ) {
			return '1=0';
		}

		$placeholders = implode( ',', array_fill( 0, count( $campaign_ids ), '%d' ) );
		$be_table     = $wpdb->prefix . 'mint_broadcast_emails';
		$bm_table     = $wpdb->prefix . 'mint_broadcast_email_meta';

		return $wpdb->prepare(
			"c1.id NOT IN (
				SELECT DISTINCT be.contact_id
				FROM {$be_table} be
				INNER JOIN {$bm_table} bm ON be.id = bm.mint_email_id
				WHERE be.contact_id IS NOT NULL AND be.campaign_id IN ({$placeholders})
				  AND bm.meta_key = 'is_open' AND bm.meta_value = '1'
			)",
			...$campaign_ids
		);
	}

	private function email_was_sent( string $filter_name, array $filter_value, array $filter = array() ): string {
		global $wpdb;

		$campaign_ids = array_filter( array_map( 'intval', $filter_value ), function( $v ) { return $v > 0; } );
		if ( empty( $campaign_ids ) ) {
			// No campaign scope: any sent email (campaign, automation or single email).
			$in_or_not = ( isset( $filter['operator'] ) && 'none' === $filter['operator'] ) ? 'NOT IN' : 'IN';
			$be_table  = $wpdb->prefix . 'mint_broadcast_emails';
			return "c1.id {$in_or_not} (
				SELECT DISTINCT contact_id FROM {$be_table}
				WHERE contact_id IS NOT NULL AND status = 'sent'
			)";
		}

		$operator     = isset( $filter['operator'] ) ? $filter['operator'] : 'any';
		$placeholders = implode( ',', array_fill( 0, count( $campaign_ids ), '%d' ) );
		$be_table     = $wpdb->prefix . 'mint_broadcast_emails';

		if ( 'none' === $operator ) {
			return $wpdb->prepare(
				"c1.id NOT IN (
					SELECT DISTINCT contact_id FROM {$be_table}
					WHERE contact_id IS NOT NULL AND campaign_id IN ({$placeholders}) AND status = 'sent'
				)",
				...$campaign_ids
			);
		}

		if ( 'all' === $operator ) {
			$count = count( $campaign_ids );
			return $wpdb->prepare(
				"c1.id IN (
					SELECT contact_id FROM {$be_table}
					WHERE campaign_id IN ({$placeholders}) AND status = 'sent'
					GROUP BY contact_id
					HAVING COUNT(DISTINCT campaign_id) = %d
				)",
				...array_merge( $campaign_ids, array( $count ) )
			);
		}

		return $wpdb->prepare(
			"c1.id IN (
				SELECT DISTINCT contact_id FROM {$be_table}
				WHERE campaign_id IN ({$placeholders}) AND status = 'sent'
			)",
			...$campaign_ids
		);
	}

	private function email_not_sent( string $filter_name, array $filter_value, array $filter = array() ): string {
		global $wpdb;

		$campaign_ids = array_filter( array_map( 'intval', $filter_value ), function( $v ) { return $v > 0; } );
		if ( empty( $campaign_ids ) ) {
			return '1=0';
		}

		$placeholders = implode( ',', array_fill( 0, count( $campaign_ids ), '%d' ) );
		$be_table     = $wpdb->prefix . 'mint_broadcast_emails';

		return $wpdb->prepare(
			"c1.id NOT IN (
				SELECT DISTINCT contact_id FROM {$be_table}
				WHERE contact_id IS NOT NULL AND campaign_id IN ({$placeholders}) AND status = 'sent'
			)",
			...$campaign_ids
		);
	}

	private function email_bounced( string $filter_name, array $filter_value, array $filter = array() ): string {
		global $wpdb;

		$operator     = isset( $filter['operator'] ) ? $filter['operator'] : 'any';
		$campaign_ids = array_filter( array_map( 'intval', $filter_value ), function( $v ) { return $v > 0; } );
		$be_table     = $wpdb->prefix . 'mint_broadcast_emails';

		$campaign_clause = '';
		$prepare_args    = array();

		if ( ! empty( $campaign_ids ) ) {
			$placeholders    = implode( ',', array_fill( 0, count( $campaign_ids ), '%d' ) );
			$campaign_clause = " AND campaign_id IN ({$placeholders})";
			$prepare_args    = $campaign_ids;
		}

		$in_or_not = ( 'none' === $operator ) ? 'NOT IN' : 'IN';
		$raw_sql   = "c1.id {$in_or_not} (
			SELECT DISTINCT contact_id FROM {$be_table}
			WHERE contact_id IS NOT NULL AND status = 'failed'{$campaign_clause}
		)";

		return ! empty( $prepare_args ) ? $wpdb->prepare( $raw_sql, ...$prepare_args ) : $raw_sql;
	}

	private function clicked_any_link( string $filter_name, array $filter_value, array $filter = array() ): string {
		global $wpdb;

		$be_table      = $wpdb->prefix . 'mint_broadcast_emails';
		$bm_table      = $wpdb->prefix . 'mint_broadcast_email_meta';
		$timeframe_sql = $this->build_timeframe_sql( $filter, 'bm.created_at' );

		return "c1.id IN (
			SELECT DISTINCT be.contact_id
			FROM {$be_table} be
			INNER JOIN {$bm_table} bm ON be.id = bm.mint_email_id
			WHERE bm.meta_key = 'is_click' AND bm.meta_value = '1'{$timeframe_sql}
		)";
	}

	private function not_clicked_any_link( string $filter_name, array $filter_value, array $filter = array() ): string {
		global $wpdb;

		$be_table      = $wpdb->prefix . 'mint_broadcast_emails';
		$bm_table      = $wpdb->prefix . 'mint_broadcast_email_meta';
		$timeframe_sql = $this->build_timeframe_sql( $filter, 'bm.created_at' );

		return "c1.id NOT IN (
			SELECT DISTINCT be.contact_id
			FROM {$be_table} be
			INNER JOIN {$bm_table} bm ON be.id = bm.mint_email_id
			WHERE be.contact_id IS NOT NULL AND bm.meta_key = 'is_click' AND bm.meta_value = '1'{$timeframe_sql}
		)";
	}

	private function opened_email( string $filter_name, array $filter_value, array $filter = array() ): string {
		global $wpdb;

		$operator      = isset( $filter['operator'] ) ? $filter['operator'] : 'any';
		$campaign_ids  = array_filter( array_map( 'intval', $filter_value ), function( $v ) { return $v > 0; } );
		$timeframe_sql = $this->build_timeframe_sql( $filter, 'bm.created_at' );
		$be_table      = $wpdb->prefix . 'mint_broadcast_emails';
		$bm_table      = $wpdb->prefix . 'mint_broadcast_email_meta';

		$campaign_clause = '';
		$prepare_args    = array();

		if ( ! empty( $campaign_ids ) ) {
			$placeholders    = implode( ',', array_fill( 0, count( $campaign_ids ), '%d' ) );
			$campaign_clause = " AND be.campaign_id IN ({$placeholders})";
			$prepare_args    = $campaign_ids;
		}

		if ( 'none' === $operator ) {
			$raw = "c1.id NOT IN (
				SELECT DISTINCT be.contact_id
				FROM {$be_table} be
				INNER JOIN {$bm_table} bm ON be.id = bm.mint_email_id
				WHERE be.contact_id IS NOT NULL AND bm.meta_key = 'is_open' AND bm.meta_value = '1'{$campaign_clause}{$timeframe_sql}
			)";
			return ! empty( $prepare_args ) ? $wpdb->prepare( $raw, ...$prepare_args ) : $raw;
		}

		if ( 'all' === $operator && ! empty( $campaign_ids ) ) {
			$count = count( $campaign_ids );
			return $wpdb->prepare(
				"c1.id IN (
					SELECT be.contact_id
					FROM {$be_table} be
					INNER JOIN {$bm_table} bm ON be.id = bm.mint_email_id
					WHERE bm.meta_key = 'is_open' AND bm.meta_value = '1'{$campaign_clause}{$timeframe_sql}
					GROUP BY be.contact_id
					HAVING COUNT(DISTINCT be.campaign_id) = %d
				)",
				...array_merge( $campaign_ids, array( $count ) )
			);
		}

		$raw = "c1.id IN (
			SELECT DISTINCT be.contact_id
			FROM {$be_table} be
			INNER JOIN {$bm_table} bm ON be.id = bm.mint_email_id
			WHERE bm.meta_key = 'is_open' AND bm.meta_value = '1'{$campaign_clause}{$timeframe_sql}
		)";
		return ! empty( $prepare_args ) ? $wpdb->prepare( $raw, ...$prepare_args ) : $raw;
	}

	private function clicked_link( string $filter_name, array $filter_value, array $filter = array() ): string {
		global $wpdb;

		$operator      = isset( $filter['operator'] ) ? $filter['operator'] : 'any';
		$campaign_ids  = array_filter( array_map( 'intval', $filter_value ), function( $v ) { return $v > 0; } );
		$timeframe_sql = $this->build_timeframe_sql( $filter, 'bm.created_at' );
		$be_table      = $wpdb->prefix . 'mint_broadcast_emails';
		$bm_table      = $wpdb->prefix . 'mint_broadcast_email_meta';

		$campaign_clause = '';
		$prepare_args    = array();

		if ( ! empty( $campaign_ids ) ) {
			$placeholders    = implode( ',', array_fill( 0, count( $campaign_ids ), '%d' ) );
			$campaign_clause = " AND be.campaign_id IN ({$placeholders})";
			$prepare_args    = $campaign_ids;
		}

		if ( 'none' === $operator ) {
			$raw = "c1.id NOT IN (
				SELECT DISTINCT be.contact_id
				FROM {$be_table} be
				INNER JOIN {$bm_table} bm ON be.id = bm.mint_email_id
				WHERE be.contact_id IS NOT NULL AND bm.meta_key = 'is_click' AND bm.meta_value = '1'{$campaign_clause}{$timeframe_sql}
			)";
			return ! empty( $prepare_args ) ? $wpdb->prepare( $raw, ...$prepare_args ) : $raw;
		}

		if ( 'all' === $operator && ! empty( $campaign_ids ) ) {
			$count = count( $campaign_ids );
			return $wpdb->prepare(
				"c1.id IN (
					SELECT be.contact_id
					FROM {$be_table} be
					INNER JOIN {$bm_table} bm ON be.id = bm.mint_email_id
					WHERE bm.meta_key = 'is_click' AND bm.meta_value = '1'{$campaign_clause}{$timeframe_sql}
					GROUP BY be.contact_id
					HAVING COUNT(DISTINCT be.campaign_id) = %d
				)",
				...array_merge( $campaign_ids, array( $count ) )
			);
		}

		$raw = "c1.id IN (
			SELECT DISTINCT be.contact_id
			FROM {$be_table} be
			INNER JOIN {$bm_table} bm ON be.id = bm.mint_email_id
			WHERE bm.meta_key = 'is_click' AND bm.meta_value = '1'{$campaign_clause}{$timeframe_sql}
		)";
		return ! empty( $prepare_args ) ? $wpdb->prepare( $raw, ...$prepare_args ) : $raw;
	}

	private function total_opens_count( string $filter_name, array $filter_value, array $filter = array() ): string {
		global $wpdb;

		$be_table      = $wpdb->prefix . 'mint_broadcast_emails';
		$bm_table      = $wpdb->prefix . 'mint_broadcast_email_meta';
		$sql_op        = $this->get_frequency_operator( isset( $filter['operator'] ) ? $filter['operator'] : 'more_than' );
		$count         = max( 0, intval( isset( $filter['count'] ) ? $filter['count'] : 0 ) );
		$timeframe_sql = $this->build_timeframe_sql( $filter, 'bm.created_at' );

		return $wpdb->prepare(
			"c1.id IN (
				SELECT be.contact_id
				FROM {$be_table} be
				INNER JOIN {$bm_table} bm ON be.id = bm.mint_email_id
				WHERE bm.meta_key = 'is_open' AND bm.meta_value = '1'{$timeframe_sql}
				GROUP BY be.contact_id
				HAVING COUNT(bm.id) {$sql_op} %d
			)",
			$count
		);
	}

	private function total_clicks_count( string $filter_name, array $filter_value, array $filter = array() ): string {
		global $wpdb;

		$be_table      = $wpdb->prefix . 'mint_broadcast_emails';
		$bm_table      = $wpdb->prefix . 'mint_broadcast_email_meta';
		$sql_op        = $this->get_frequency_operator( isset( $filter['operator'] ) ? $filter['operator'] : 'more_than' );
		$count         = max( 0, intval( isset( $filter['count'] ) ? $filter['count'] : 0 ) );
		$timeframe_sql = $this->build_timeframe_sql( $filter, 'bm.created_at' );

		return $wpdb->prepare(
			"c1.id IN (
				SELECT be.contact_id
				FROM {$be_table} be
				INNER JOIN {$bm_table} bm ON be.id = bm.mint_email_id
				WHERE bm.meta_key = 'is_click' AND bm.meta_value = '1'{$timeframe_sql}
				GROUP BY be.contact_id
				HAVING COUNT(bm.id) {$sql_op} %d
			)",
			$count
		);
	}

	private function emails_received_count( string $filter_name, array $filter_value, array $filter = array() ): string {
		global $wpdb;

		$be_table      = $wpdb->prefix . 'mint_broadcast_emails';
		$sql_op        = $this->get_frequency_operator( isset( $filter['operator'] ) ? $filter['operator'] : 'more_than' );
		$count         = max( 0, intval( isset( $filter['count'] ) ? $filter['count'] : 0 ) );
		$timeframe_sql = $this->build_timeframe_sql( $filter, 'created_at' );

		return $wpdb->prepare(
			"c1.id IN (
				SELECT contact_id FROM {$be_table}
				WHERE status = 'sent'{$timeframe_sql}
				GROUP BY contact_id
				HAVING COUNT(*) {$sql_op} %d
			)",
			$count
		);
	}

	private function engagement_score( string $filter_name, array $filter_value, array $filter = array() ): string {
		global $wpdb;

		$score = min( 100, max( 0, intval( isset( $filter['score'] ) ? $filter['score'] : 0 ) ) );

		$operator_map = array(
			'higher_than' => '>',
			'lower_than'  => '<',
			'equals'      => '=',
			'not_equals'  => '!=',
		);
		$raw_op = isset( $filter['operator'] ) ? $filter['operator'] : '';
		$sql_op = isset( $operator_map[ $raw_op ] ) ? $operator_map[ $raw_op ] : '>';

		return $wpdb->prepare( "c1.scores {$sql_op} %d", $score );
	}
}
