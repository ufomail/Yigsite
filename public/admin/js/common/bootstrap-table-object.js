/**
 * 初始化 BootStrap Table 的封装
 *
 * 约定：toolbar的id为 (bstableId + "Toolbar")
 *
 * @author fengshuonan
 */
(function () {
    var BSTable = function (bstableId, url, columns, pageSize, callback) {
        this.btInstance = null;
        this.bstableId = bstableId;
        this.url = url;
        this.method = "post";
        this.paginationType = "server";
        this.toolbarId = bstableId + "Toolbar";
        this.columns = columns;
        this.pageSize = pageSize || 20;
        this.data = {};
        this.queryParams = {};
        this.callback = callback;
        // 默认排序（由 index.html 模板传递）
        this.sortName = undefined;
        this.sortOrder = undefined;
        // 树形列表支持
        this.treeShowField = undefined;
    };

    BSTable.prototype = {
        init: function () {
            var tableId = this.bstableId;
            var options = {
                contentType: "application/x-www-form-urlencoded",
                url: this.url,
                method: this.method,
                toolbar: "#" + this.toolbarId,
                striped: true,
                cache: false,
                sortable: true,
                sortOrder: "desc",
                pageNumber: 1,
                pageSize: this.pageSize,
                pageList: [20, 50, 100, 500],
                queryParamsType: 'limit',
                queryParams: function (param) {
                    param.lastIndex = $("#lastIndex").val();
                    return $.extend(this.queryParams, param);
                },
                sidePagination: this.paginationType,
                search: false,
                showSearch: true,
                strictSearch: true,
                showColumns: true,
                showRefresh: true,
                showToggle: true,
                minimumCountColumns: 2,
                clickToSelect: true,
                searchOnEnterKey: true,
                columns: this.columns,
                height: this.height,
                icons: {
                    refresh: 'glyphicon-repeat',
                    toggle: 'glyphicon-list-alt',
                    columns: 'glyphicon-list'
                },
                iconSize: 'outline',
                responseHandler: function (res) {
                    if (res && res.lastIndex) {
                        $("#lastIndex").val(res.lastIndex);
                    }
                    return res;
                },
                dataField: 'data',
                totalField: 'count',
                onLoadSuccess: this.callback
            };

            // 默认排序
            if (this.sortName) {
                options.sortName = this.sortName;
            }
            if (this.sortOrder) {
                options.sortOrder = this.sortOrder;
            }

            // 树形列表模式：无分页
            if (this.treeShowField) {
                options.pagination = false;
                options.treeView = true;
                options.treeShowField = this.treeShowField;
            }

            this.btInstance = $('#' + tableId).bootstrapTable(options);
            return this;
        },
        /**
         * 向后台传递的自定义参数
         * @param param
         */
        setQueryParams: function (param) {
            this.queryParams = param;
        },
        /**
         * 设置分页方式：server 或者 client
         */
        setPaginationType: function (type) {
            this.paginationType = type;
        },

        /**
         * 设置ajax post请求时候附带的参数
         */
        set: function (key, value) {
            if (typeof key == "object") {
                for (var i in key) {
                    if (typeof i == "function")
                        continue;
                    this.data[i] = key[i];
                }
            } else {
                this.data[key] = (typeof value == "undefined") ? $("#" + key).val() : value;
            }
            return this;
        },

        /**
         * 设置ajax post请求时候附带的参数
         */
        setData: function (data) {
            this.data = data;
            return this;
        },

        /**
         * 清空ajax post请求参数
         */
        clear: function () {
            this.data = {};
            return this;
        },

        /**
         * 刷新 bootstrap 表格
         * Refresh the remote server data,
         * you can set {silent: true} to refresh the data silently,
         * and set {url: newUrl} to change the url.
         * To supply query params specific to this request, set {query: {foo: 'bar'}}
         */
        refresh: function (parms) {
            if (typeof parms != "undefined") {
                this.btInstance.bootstrapTable('refresh', parms);
            } else {
                this.btInstance.bootstrapTable('refresh');
            }
        }
    };

    window.BSTable = BSTable;

}());