=== PEX SEO ===
Contributors: portugalexplorer
Tags: seo, schema, sitemap, redirects, meta description
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.9.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Titles, descriptions, structured data, redirects, a site audit and AI suggestions in one light plugin.

== Description ==

* Titles and descriptions for every page, category and content type, with a search preview.
* Edit the titles and descriptions of the whole site on one screen.
* Site audit: duplicate titles, missing descriptions, pages no one links to, images without alternative text and more.
* Internal link suggestions: pages that mention a topic and do not link to it yet.
* Structured data for the business, pages, articles and breadcrumbs, plus templates for tours, events, services, products and others.
* Products: price and availability for search engines, from WooCommerce or from the fields of any content type, and an optional feed for Google Merchant Center.
* Search Console: clicks, positions, opportunities and the index status of each page.
* What to change on each page to rise in a search that is close to the first places.
* A monthly report by email with your brand, and alerts when visits fall or errors appear.
* One panel for all your sites, with a read-only connection that each site can turn off.
* A map of the site that shows how many clicks away from the home page each page is.
* Author pages can go to the home page, so their addresses do not reveal user names.
* Redirects, automatic redirects when an address changes, and a log of addresses that were not found.
* Works with the sitemap built into WordPress and leaves hidden pages out of it.
* Import from Rank Math and Yoast, with a preview before anything is written.
* Breadcrumbs with the shortcode [pex_breadcrumbs].
* AI suggestions for titles, descriptions and alternative text, through the AI provider you connected in WordPress 7.0 or later.
* Abilities for AI assistants connected to WordPress, always limited by the permissions of the user.

While another SEO plugin is active, PEX SEO stays in safe mode and changes nothing on the public site.

== External services ==

No external service is contacted unless you turn it on or ask for it.

* AI suggestions: when you press "Suggest with AI", the page title, text, focus keyword and site name, or the chosen image, are sent to the AI provider you connected in WordPress. The terms and privacy policy of that provider apply.
* Google Search Console (off by default): if you connect it, with a Google client that you create, the plugin asks Google once a day, and when you press the button, for the search results of your site. It sends the address of the property, and the address of a page when you ask for its index status. Access is read-only. It uses accounts.google.com, oauth2.googleapis.com, www.googleapis.com and searchconsole.googleapis.com. See https://developers.google.com/terms and https://policies.google.com/privacy.
* IndexNow (off by default): when turned on, the address of each published or updated page is sent to api.indexnow.org, which shares it with the participating search engines. See https://www.indexnow.org/terms and https://www.indexnow.org/documentation.
* All-sites panel (off by default): if you use a site as the panel, it asks each site that you connected, once a day and when you press the button, for its totals. The request goes straight from one of your sites to the other and carries a signature, never the secret. The answer has the name and address of the site, the score, the visits from Google, the number of problems and the number of missing addresses. No other service takes part.
* Updates: WordPress asks raw.githubusercontent.com, about twice a day, which is the latest version of this plugin, and downloads it from there when you update. The question sends nothing about the site. The download is made by WordPress, which adds the address of the site as it does with any plugin. See https://docs.github.com/site-policy.

== Privacy ==

The log of missing addresses keeps the address, the page the visitor came from and a counter. It does not keep IP addresses or browser details.

== Installation ==

1. Upload the plugin and activate it.
2. If you use Rank Math or Yoast, open PEX SEO, Import, check the preview and import.
3. Deactivate the other SEO plugin.
4. Open PEX SEO, Overview, and analyse the site.

== Changelog ==

= 0.9.0 =
* New option: leave the name of the site out of titles that go over 60 characters, so that Google does not cut them. Off by default.
* Other plugins can give a title, a description and a focus keyword for a page through the pex_seo_defaults filter. They are used while the fields of the page are empty.

= 0.8.0 =
* The analysis reads what visitors see on pages built with Elementor and what shortcodes show, without opening the pages. Fewer false warnings about little text, missing links and pages nobody links to.
* Pages built only with Elementor get an automatic description from their own text.
* Other plugins can give the content of a page through the pex_seo_content filter, and leave pages out of the analysis through pex_seo_analyse.

= 0.7.0 =
* Verification codes for Pinterest and Yandex, also copied by the import from Rank Math and Yoast SEO.
* Pages and categories can be left out of the sitemap by their IDs. The import copies the ones left out in Rank Math.
* The sitemap no longer lists pages with a password, or pages whose canonical address is another page.
* Automatic descriptions leave out addresses written in the text, and use the long headings of pages that have no paragraphs.
* Other plugins can give the size and the alternative text of the sharing image through the pex_seo_head_data filter.

= 0.6.0 =
* The site analysis no longer strains large sites: it works in short steps with breaks, tries again when the server fails, continues where it stopped and keeps the earlier results meanwhile.
* The import copies the structured data made by hand in Rank Math, and turns llms.txt on when it was on there. Running it again on a site that was already imported only adds what is missing.
* Structured data accepts variables such as {title}, {url}, {image}, {published} and {seo_description}.

= 0.5.0 =
* New versions appear on the updates screen of WordPress, like any other plugin.
* The panel shows which sites have an older version of the plugin.

= 0.4.1 =
* Import has its own tab again.

= 0.4.0 =
* A panel with the score, visits and problems of all your sites. The connection is read-only, off by default, and each site can turn it off.

= 0.3.0 =
* Monthly report by email with your brand, with a preview, and alerts when something goes wrong. Both are off by default.
* Overview: the next steps are sorted by the visits you could gain, estimated from Google data.
* Google: each search close to the first places says what to change on its page.
* Images: write all missing texts with AI, review them and save them together.
* Products: the settings fold away once they are done.
* Import moved into Settings.

= 0.2.2 =
* Products: the lists of fields leave out what other plugins keep for themselves, galleries, links and dates. A button shows them all.

= 0.2.1 =
* Products: fields that start with "_" are listed, the price field is proposed, and the availability of several products can be set at once.
* Redirects: import a list, with a warning when the new address does not exist yet, keep redirects turned off until you need them, and redirect old addresses that end in a query string.
* Automatic descriptions no longer pick up menus saved by page builders.
* The internal templates of JetEngine and other builders are hidden from search engines.

= 0.2.0 =
* New screens, with a map of the site and a side panel to fix one page after another.
* Search Console connection.
* Products with price and availability, and an optional Merchant Center feed.
* Author pages, date archives and media pages can be redirected.
* Pages without a featured image use the first picture of the content on social networks.
* The sitemap repairs its own address after another SEO plugin is deactivated.
* The import now warns about what would change when Rank Math is deactivated, and ignores its default opening hours.

= 0.1.1 =
* Redirect patterns from Rank Math now behave the same after importing.
* Imports opening hours, coordinates and author page visibility from Rank Math.

= 0.1.0 =
* First version.
