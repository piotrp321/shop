<#-- The footer under the form of every login page of the realm shop: the way back to the store and its privacy policy
     (docs/features/store-design/spec.md, „Strony logowania realmu shop”). storeUrl, backToStore and privacyPolicy are
     localizationTexts of the realm, so the address is that of the environment. -->
<#macro content>
  <p class="worf-footer">
    <a href="${msg("storeUrl")}">${msg("backToStore")}</a>
    <a href="${msg("storeUrl")}/polityka-prywatnosci">${msg("privacyPolicy")}</a>
  </p>
</#macro>
