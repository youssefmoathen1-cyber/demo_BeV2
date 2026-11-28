// assets/js/select2-ar.js
(function($) {
    "use strict";
    $.fn.select2.defaults.set("language", {
        errorLoading: function() {
            return "لا يمكن تحميل النتائج";
        },
        inputTooLong: function(args) {
            var overChars = args.input.length - args.maximum;
            return "الرجاء حذف " + overChars + " حرف";
        },
        inputTooShort: function(args) {
            var remainingChars = args.minimum - args.input.length;
            return "الرجاء إضافة " + remainingChars + " حرف";
        },
        loadingMore: function() {
            return "جاري تحميل نتائج إضافية...";
        },
        maximumSelected: function(args) {
            return "تستطيع إختيار " + args.maximum + " بنود فقط";
        },
        noResults: function() {
            return "لا توجد نتائج";
        },
        searching: function() {
            return "جاري البحث...";
        }
    });
})(jQuery);