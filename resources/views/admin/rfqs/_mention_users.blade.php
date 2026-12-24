{{--
    Everyone who can be @mentioned, with their roles and picture, for the
    dropdown in admin.js (RfqComment::mentionDirectory()), kept as inert
    JSON so it never runs as markup. Any page with a .js-mention-input
    includes it; @once keeps it to one per page however many include it
    (the RFQ page, Messages → RFQ comments, GM Assistant's Submit prompt).
--}}
@once
    <script type="application/json" id="rfq-mention-users">{!! json_encode(\App\Models\RfqComment::mentionDirectory(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
@endonce
