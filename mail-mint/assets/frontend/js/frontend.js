jQuery(document).ready(function ($) {
    /**
     * Translated strings, localized from
     * /app/Internal/Frontend/FrontendAssets.php::enqueue_form_assets().
     * The English literal is kept as a fallback so the form still renders
     * readable text if the localized data is missing.
     */
    function mrmText(key, fallback) {
        var strings = (window.MRM_Frontend_Vars && window.MRM_Frontend_Vars.i18n) || {};
        return strings[key] || fallback;
    }

    /**
     * Inline Validation System
     */
    function initFormValidation($form) {
        // Idempotent — safe to call again for forms injected after page load.
        if ($form.data('mrmValidationInit')) {
            return;
        }
        $form.data('mrmValidationInit', true);

        $form.find('[required]').each(function() {
            var $field = $(this);
            var $formGroup = $field.closest('.mrm-form-group, .mrm-input-group');

            // Add error message container if not exists
            if ($formGroup.length && !$formGroup.find('.mrm-validation-error').length) {
                $formGroup.append($('<span class="mrm-validation-error"></span>').text(mrmText('required', 'This field is required')));
            }

            // Override browser default validation tooltip
            $field.on('invalid', function(e) {
                e.preventDefault();
                showFieldError($field);
            });

            // Clear error on input
            $field.on('input change', function() {
                clearFieldError($field);
            });
        });
    }

    function initInlineValidation() {
        // Add validation error container after each required field
        $('.mrm-form-wrapper-inner form').each(function() {
            initFormValidation($(this));
        });
    }

    function showFieldError($field) {
        var $formGroup = $field.closest('.mrm-form-group, .mrm-input-group');
        var errorMessage = getValidationMessage($field);
        
        $formGroup.addClass('has-error');
        $formGroup.find('.mrm-validation-error').text(errorMessage);
    }

    function clearFieldError($field) {
        var $formGroup = $field.closest('.mrm-form-group, .mrm-input-group');
        $formGroup.removeClass('has-error');
    }

    function getValidationMessage($field) {
        var field = $field[0];
        
        if (field.validity.valueMissing) {
            return mrmText('required', 'This field is required');
        }
        if (field.validity.typeMismatch) {
            if (field.type === 'email') {
                return mrmText('invalidEmail', 'Please enter a valid email address');
            }
            return mrmText('invalidValue', 'Please enter a valid value');
        }
        if (field.validity.patternMismatch) {
            return mrmText('patternMismatch', 'Please match the requested format');
        }

        return mrmText('invalidField', 'Please fill out this field correctly');
    }

    function validateForm($form) {
        var isValid = true;
        
        $form.find('[required]').each(function() {
            var $field = $(this);
            var field = $field[0];
            
            if (!field.checkValidity()) {
                showFieldError($field);
                isValid = false;
            } else {
                clearFieldError($field);
            }
        });
        
        // Focus first invalid field
        if (!isValid) {
            $form.find('.has-error').first().find('input, select, textarea').focus();
        }
        
        return isValid;
    }

    // Initialize inline validation
    initInlineValidation();

    /**
     * Shortcode form submission ajax
     */

    // Delegated so forms injected after page load (page builders, popups,
    // AJAX-rendered sections) are still handled.
    $(document).on("submit", ".mrm-form-wrapper-inner form", function (e){
        e.preventDefault();

        // Run inline validation first
        initFormValidation($(this));
        if (!validateForm($(this))) {
            return false;
        }
        
        $(this).find(".response").html("");
        $(this).find(".mrm-submit-button").addClass("show-loader");
        $(this).find(".mrm-submit-button").attr('disabled','disabled');
        let that = this;
        var data = new FormData();
        data.append( "post_data", $(that).serialize() );
        data.append( "wp_nonce", window.MRM_Frontend_Vars.nonce ); // This nonce is created in the following file: /app/Internal/Frontend/FrontendAssets.php
        data.append( "action", "mrm_submit_form");
        // Capture source URL and UTM parameters for submission tracking.
        data.append( "source_url", window.location.href );
        var _mintUrlParams = new URLSearchParams( window.location.search );
        [ "utm_source", "utm_medium", "utm_campaign", "utm_term", "utm_content" ].forEach( function( key ) {
            if ( _mintUrlParams.has( key ) ) {
                data.append( key, _mintUrlParams.get( key ) );
            }
        } );
        fetch(window.MRM_Frontend_Vars.rest_api_url+"mint-mail/v1/mint-form-submit",
            {
                method: "POST",
                body: data
            })
            .then(function(res){ return res.json(); })
            .then(function(response){
                $(that).find(".mrm-submit-button").removeClass("show-loader");
                $(that).find(".mrm-submit-button").removeAttr('disabled');
                if (response.status === "success") {
                    $(".response").addClass("mintmrm-success");
                    $(".response").removeClass("mintmrm-error");
                    $(that).find(".mrm-submit-button").removeClass("show-loader");
                    if (response.confirmation_type === "same_page") {
                        if (response.after_form_submission === "hide_form") {
                            $(".mrm-form-wrapper form").hide();
                            $(".mrm-form-wrapper").hide();
                        } else if (
                            response.after_form_submission === "reset_form"
                        ) {
                            $("#mrm-form")[0].reset();
                        }
                    }
                    if (response.confirmation_type === "to_a_page") {
                        if (response.redirect_page) {
                            setTimeout(function () {
                                window.location.href = response.redirect_page;
                            }, 2000);
                        } else {
                            setTimeout(function () {
                                $(that).find(".response").text(
                                    mrmText('redirectNotFound', 'Redirect URL not found')
                                );
                            }, 2000);
                        }
                    }
                    if (response.confirmation_type === "to_a_custom_url") {
                        if (response.custom_url !== "") {
                            setTimeout(function () {
                                window.location.href = response.custom_url;
                            }, 1000);
                        }
                    }
                    if (response.confirmation_type === "download") {
                        fetch(response.file_url)
                            .then(response => response.blob())
                            .then(blob => {
                                const url = window.URL.createObjectURL(blob);
                                const link = document.createElement('a');
                                link.href = url;
                                link.download = response.file_name || 'download';
                                link.style.display = 'none';
                                
                                document.body.appendChild(link);
                                link.click();
                                document.body.removeChild(link);
                                
                                // Clean up the object URL
                                window.URL.revokeObjectURL(url);
                            })
                            .catch(error => {
                                console.error('Download failed:', error);
                                // Fallback to direct link
                                window.open(response.file_url, '_blank');
                            });
                            
                        if (response.after_form_submission === "hide_form") {
                            $(".mrm-form-wrapper form").hide();
                            $(".mrm-form-wrapper").hide();
                        } else if (response.after_form_submission === "reset_form") {
                            $("#mrm-form")[0].reset();
                        }
                    }
                    $(that).parent().find(".response").html(response.message);
                    $(that).find(".response").html(response.message);
                } else if (response.status == "failed") {
                    $(that).find(".response").addClass("mintmrm-error");
                    $(that).find(".response").removeClass("mintmrm-success");
                    $(that).find(".response").html(response.message);
                    $(that).find(".mrm-submit-button").removeAttr('disabled');
                }

            })
            .catch(function(){
                // Network failure, or a response body that is not valid JSON —
                // e.g. a PHP notice printed ahead of the REST payload. Without
                // this the button stays disabled and spinning forever.
                $(that).find(".mrm-submit-button").removeClass("show-loader");
                $(that).find(".mrm-submit-button").removeAttr('disabled');
                $(that).find(".response").addClass("mintmrm-error");
                $(that).find(".response").removeClass("mintmrm-success");
                $(that).find(".response").html(
                    (window.MRM_Frontend_Vars && window.MRM_Frontend_Vars.error_message)
                        ? window.MRM_Frontend_Vars.error_message
                        : "Something went wrong. Please try again."
                );
            })
    })

    /**
     * Email preference page ([preference_page]).
     */
    var $prefForm = $("#mrm-preference-form");

    if ($prefForm.length) {
        var $prefResponse = $(".mintmrm-pref-response");
        var $prefButton = $prefForm.find(".mrm-pref-submit-button");

        var showPrefMessage = function (type, message) {
            $prefResponse
                .removeClass("mintmrm-success mintmrm-error")
                .addClass(type === "success" ? "mintmrm-success" : "mintmrm-error")
                .text(message);
        };

        // Show the warning only while "unsubscribe from all" is chosen.
        var syncStatusWarning = function () {
            var chosen = $prefForm.find('input[name="status"]:checked').val();
            $prefForm.find("[data-pref-show-for]").each(function () {
                this.hidden = $(this).data("prefShowFor") !== chosen;
            });
        };
        $prefForm.on("change", 'input[name="status"]', syncStatusWarning);
        syncStatusWarning();

        $prefForm.on("click", "[data-pref-select]", function () {
            var checked = $(this).data("prefSelect") === "all";
            $prefForm.find('.mintmrm-pref-list-item:not([hidden]) input[name="mrm_list[]"]').prop("checked", checked);
        });

        $prefForm.on("input", ".mintmrm-pref-list-search", function () {
            var term = $(this).val().toLowerCase().trim();
            var visible = 0;
            $prefForm.find(".mintmrm-pref-list-item").each(function () {
                var match = term === "" || String($(this).data("title")).indexOf(term) !== -1;
                this.hidden = !match;
                if (match) {
                    visible++;
                }
            });
            $prefForm.find(".mintmrm-pref-list-none").prop("hidden", visible !== 0);
        });

        $prefForm.on("submit", function (e) {
            e.preventDefault();

            if ($prefForm.data("preview") === 1 || $prefButton.prop("disabled")) {
                return;
            }

            var initialStatus = String($prefForm.data("status") || "");
            var chosenStatus = $prefForm.find('input[name="status"]:checked').val();
            var data = new FormData();
            data.append("post_data", $prefForm.serialize());
            data.append("wp_nonce", window.MRM_Frontend_Vars.nonce); // Created in /app/Internal/Frontend/FrontendAssets.php.

            $prefResponse.removeClass("mintmrm-success mintmrm-error").text("");
            $prefButton.addClass("show-loader").prop("disabled", true).attr("aria-busy", "true");

            fetch(window.MRM_Frontend_Vars.rest_api_url + "mint-mail/v1/mint-preference-submit", {
                method: "POST",
                body: data,
                credentials: "same-origin"
            })
                .then(function (res) {
                    return res.json();
                })
                .then(function (response) {
                    if (response && response.status === "success") {
                        // A status change alters the choices on the page, so reload to show
                        // them; the page then shows the saved message itself.
                        if (chosenStatus && chosenStatus !== initialStatus) {
                            var url = new URL(window.location.href);
                            url.searchParams.set("mrm_saved", "1");
                            window.location.replace(url.toString());
                            return;
                        }
                        showPrefMessage("success", response.message);
                    } else {
                        showPrefMessage("error", (response && response.message) || window.MRM_Frontend_Vars.error_message);
                    }
                })
                .catch(function () {
                    showPrefMessage("error", window.MRM_Frontend_Vars.error_message || "Something went wrong. Please try again.");
                })
                .finally(function () {
                    $prefButton.removeClass("show-loader").prop("disabled", false).removeAttr("aria-busy");
                });
        });
    }

    /**
     * Set cokokie
     * @param name
     * @param value
     * @param daysToLive
     */
    function setCookie(cName, cValue, expDays) {
        let date = new Date();
        date.setTime(date.getTime() + expDays * 24 * 60 * 60 * 1000);
        const expires = "expires=" + date.toUTCString();

        var value = { show: cValue, expire: date.getTime() };

        document.cookie =
            cName + "=" + JSON.stringify(value) + "; " + expires + "; path=/";
    }
    /**
     * Form Close button Function
     */


    $(".mrm-form-close").on("click", function () {
        $(this).parent().parent().hide();
        var form_id = $(this).attr('form-id')
        let that = this;

        // For "every_time" frequency, clear session mark so next exit intent can re-trigger
        var formWrapper = $(this).closest('[data-exit-intent="true"]');
        if (formWrapper.length && formWrapper.attr('data-exit-intent-frequency') === 'every_time') {
            var sessionKey = 'exitIntentShownForms';
            var shownForms = JSON.parse(sessionStorage.getItem(sessionKey) || '{}');
            delete shownForms[form_id];
            sessionStorage.setItem(sessionKey, JSON.stringify(shownForms));
        }

        var data = new FormData();
        data.append( "form_id", form_id );
        data.append( "action", "set_mint_mail_cookie_for_form");
        data.append( "wp_nonce", window.MRM_Frontend_Vars.nonce ); // This nonce is created in the following file: /app/Internal/Frontend/FrontendAssets.php

        fetch(window.MRM_Frontend_Vars.rest_api_url+"mint-mail/v1/mint-form-cookie-submit",
            {
                method: "POST",
                body: data
            })
            .then(function(res){ return res.json(); })
            .then(function(response){
                if( "success" === response.status){
                    $(that).parent().parent().hide();
                }else{
                    $(that).parent().parent().hide();
                }
            })
    });

    if ($("#mint-google-recaptcha").length > 0) {
        var recaptch_mint = $('[id="mint-google-recaptcha"]');
        if(window.MRM_Frontend_Vars.recaptcha_settings.enable &&  window.MRM_Frontend_Vars.recaptcha_settings.api_version === "v2_visible"){
            recaptch_mint.append(`<script src="https://www.google.com/recaptcha/api.js" async defer></script>`)
        }
        if(window.MRM_Frontend_Vars.recaptcha_settings.enable &&  window.MRM_Frontend_Vars.recaptcha_settings.api_version === "v2_visible"){
            recaptch_mint.append(`<div class="g-recaptcha" data-sitekey="`+window.MRM_Frontend_Vars.recaptcha_settings.v2_visible.site_key+`"></div>`)

            document.addEventListener("DOMContentLoaded", function() {
                var site_key = window.MRM_Frontend_Vars.recaptcha_settings.v3_invisible.site_key;
                grecaptcha.ready(function() {
                    grecaptcha.execute(site_key, { action: "homepage" }).then(function(token) {
                        document.getElementById("g-recaptcha-response").value = token;
                    });
                });
            });
        }
    }

    $(".mint-form-button").on('click',function (){
         $(this).parent().parent().find('#mrm-popup').css("display","flex");
    })

    /**
     * Exit Intent Detection
     * Triggers popup when user moves mouse towards the top of the page (exit intent)
     * Supports frequency: once_per_session, once_per_x_days, every_time
     */
    function initExitIntentDetection() {
        const sessionKey = 'exitIntentShownForms';

        // Initialize sessionStorage
        if (!sessionStorage.getItem(sessionKey)) {
            sessionStorage.setItem(sessionKey, JSON.stringify({}));
        }

        function hasShownInSession(formId) {
            const shownForms = JSON.parse(sessionStorage.getItem(sessionKey) || '{}');
            return shownForms[formId] === true;
        }

        function markAsShownInSession(formId) {
            const shownForms = JSON.parse(sessionStorage.getItem(sessionKey) || '{}');
            shownForms[formId] = true;
            sessionStorage.setItem(sessionKey, JSON.stringify(shownForms));
        }

        function setFrequencyCookie(formId, days) {
            var date = new Date();
            date.setTime(date.getTime() + days * 24 * 60 * 60 * 1000);
            document.cookie = 'mrm_exit_intent_' + formId + '=shown; expires=' + date.toUTCString() + '; path=/';
        }

        function hasFrequencyCookie(formId) {
            return document.cookie.split('; ').some(function(row) {
                return row.startsWith('mrm_exit_intent_' + formId + '=');
            });
        }

        function canShowForm(formWrapper) {
            var formId = formWrapper.getAttribute('data-form-id');
            var frequency = formWrapper.getAttribute('data-exit-intent-frequency') || 'once_per_session';

            if (frequency === 'every_time') {
                // For every_time, still prevent multiple triggers within same mouse-exit event
                // but allow re-trigger on next exit intent
                return true;
            }

            if (frequency === 'once_per_x_days') {
                return !hasFrequencyCookie(formId);
            }

            // Default: once_per_session
            return !hasShownInSession(formId);
        }

        function markFormAsShown(formWrapper) {
            var formId = formWrapper.getAttribute('data-form-id');
            var frequency = formWrapper.getAttribute('data-exit-intent-frequency') || 'once_per_session';
            var days = parseInt(formWrapper.getAttribute('data-exit-intent-frequency-days')) || 7;

            // Always mark in session to prevent rapid re-triggers
            markAsShownInSession(formId);

            if (frequency === 'once_per_x_days') {
                setFrequencyCookie(formId, days);
            }
        }

        function showExitIntentForms() {
            var exitIntentForms = document.querySelectorAll('[data-exit-intent="true"]');

            exitIntentForms.forEach(function(formWrapper) {
                var formId = formWrapper.getAttribute('data-form-id');
                if (!formId) return;

                if (!canShowForm(formWrapper)) return;

                // Check for dismiss cookie
                var cookieExists = document.cookie.split('; ').some(function(row) {
                    return row.startsWith('mrm_form_cookie_' + formId + '=');
                });

                if (!cookieExists) {
                    formWrapper.classList.remove('mrm-form-disable');
                    formWrapper.style.display = 'flex';
                    markFormAsShown(formWrapper);
                }
            });
        }

        // Detect when mouse leaves the window from the top (exit intent)
        document.addEventListener('mouseleave', function(e) {
            if (e.clientY > 0) return;
            showExitIntentForms();
        });

        // Alternative: Detect cursor position very close to top
        let lastClientY = null;
        const exitThreshold = 0;

        document.addEventListener('mousemove', function(e) {
            const currentY = e.clientY;

            if (currentY > exitThreshold) {
                lastClientY = currentY;
                return;
            }

            if (lastClientY !== null && currentY < lastClientY) {
                showExitIntentForms();
            }

            lastClientY = currentY;
        });
    }

    // Initialize exit-intent detection when DOM is ready
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initExitIntentDetection);
    } else {
        initExitIntentDetection();
    }

    
    $('#mrm-unsubscribe-cancel').on('click', function(e) {
        e.preventDefault();
        window.close();
    });

});