import ActivityKit
import Foundation

@available(iOS 16.2, *)
struct ConnectorActivityAttributes: ActivityAttributes {
    struct Wait: Codable, Hashable, Identifiable {
        let id: String
        let station: String
        let connector: String
        let expiresAt: Double
    }

    let waits: [Wait]?
    struct ContentState: Codable, Hashable {
        let startedAt: Double
        let expiresAt: Double
        let outcome: String\n        var activeIDs: [String]? = nil

        var start: Date { Date(timeIntervalSince1970: startedAt) }
        var end: Date { Date(timeIntervalSince1970: expiresAt) }
    }

    let requestID: String
    let stationID: String
    let station: String
    let connector: String

    var destination: URL {
        var link = URLComponents()
        link.scheme = "kg.bosh.tesla.activity"
        link.host = "station"
        link.queryItems = [URLQueryItem(name: "station", value: stationID)]
        return link.url!
    }
}
