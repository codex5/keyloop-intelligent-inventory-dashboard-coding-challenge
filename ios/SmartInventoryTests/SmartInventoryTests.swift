import XCTest
@testable import SmartInventory

final class DecodingTests: XCTestCase {
    func testDecodesLoginResponseWithMicrosecondDates() throws {
        let json = """
        {"access_token":"20|abc","token_type":"bearer","expires_at":"2026-12-18T07:37:04.134893Z",
         "user":{"id":3,"email":"admin@group.example","display_name":"Gwen Group","role":"GROUP_ADMIN","dealership_ids":[1,2]}}
        """
        let r = try APIClient.decoder.decode(LoginResponse.self, from: Data(json.utf8))
        XCTAssertEqual(r.accessToken, "20|abc")
        XCTAssertEqual(r.user.displayName, "Gwen Group")
        XCTAssertEqual(r.user.dealershipIds, [1, 2])
        XCTAssertEqual(r.user.roleLabel, "Group admin")
        XCTAssertEqual(r.expiresAt.timeIntervalSince1970, 1_797_579_424.134893, accuracy: 0.001)
    }

    func testDecodesVehiclePageWithCurrentAction() throws {
        let json = """
        {"items":[{"id":37,"dealership_id":1,"vin":"NH7E4CL3FZH7WRBE0","make":"Ford","model":"Puma","year":2019,
          "trim":"SE","colour":"Grey","mileage":65219,"list_price":16750,"stocked_on":"2026-05-04","status":"AVAILABLE",
          "days_in_stock":227,"is_aging":true,"current_action":{"id":40,"vehicle_id":37,"status":"UNDER_REVIEW",
          "note":"stack check","created_by":"admin@group.example","created_at":"2026-12-17T22:59:17.000000Z",
          "days_in_stock_at_action":227}}],"total":386,"page":1,"page_size":1,"aging_threshold_days":90}
        """
        let page = try APIClient.decoder.decode(VehiclePage.self, from: Data(json.utf8))
        XCTAssertEqual(page.total, 386)
        let v = try XCTUnwrap(page.items.first)
        XCTAssertEqual(v.title, "2019 Ford Puma")
        XCTAssertTrue(v.isAging)
        XCTAssertEqual(v.currentAction?.status, .underReview)
    }

    func testDecodesSummary() throws {
        let json = """
        {"dealership_id":1,"as_of":"2026-12-17","aging_threshold_days":90,"total_vehicles":690,"total_stock_value":19303750,
         "aging_vehicles":386,"aging_stock_value":10471500,"aging_without_action":371,"oldest_days_in_stock":227,
         "actions_by_status":{"NONE":371,"WHOLESALE":2}}
        """
        let s = try APIClient.decoder.decode(Summary.self, from: Data(json.utf8))
        XCTAssertEqual(s.actionsByStatus["NONE"], 371)
        XCTAssertEqual(s.agingShare, 386.0 / 690.0, accuracy: 0.0001)
    }

    func testProblemJsonBecomesReadableError() {
        let body = Data(#"{"type":"about:blank","title":"Unauthorized","status":401,"detail":"Email or password is incorrect."}"#.utf8)
        XCTAssertEqual(APIClient.error(status: 401, data: body), .unauthorized("Email or password is incorrect."))

        let validation = Data(#"{"title":"Validation failed","status":422,"detail":"The request has invalid fields.","errors":{"status":["The selected status is invalid."]}}"#.utf8)
        XCTAssertEqual(APIClient.error(status: 422, data: validation).errorDescription, "The selected status is invalid.")
    }
}

final class FilterTests: XCTestCase {
    func testQueryItemsOnlyIncludeSetFilters() {
        XCTAssertEqual(VehicleFilter().queryItems(), [URLQueryItem(name: "sort", value: "age_desc")])

        var f = VehicleFilter()
        f.make = "Ford"; f.model = "Puma"; f.minAgeDays = 30; f.agingOnly = true
        f.actionStatus = VehicleFilter.noAction; f.sort = .priceAsc
        let q = Dictionary(uniqueKeysWithValues: f.queryItems().map { ($0.name, $0.value ?? "") })
        XCTAssertEqual(q, ["make": "Ford", "model": "Puma", "min_age_days": "30", "aging": "true",
                           "action_status": "NONE", "sort": "price_asc"])
        XCTAssertEqual(f.activeCount, 5)
        XCTAssertNil(f.queryItems(includeSort: false).first { $0.name == "sort" })
    }

    func testLabels() {
        XCTAssertEqual(Format.label("PRICE_REDUCTION_PLANNED"), "Price reduction planned")
        XCTAssertEqual(ActionStatus.noActionRequired.label, "No action required")
        XCTAssertEqual(Format.money(16750), "£16,750")
    }
}
