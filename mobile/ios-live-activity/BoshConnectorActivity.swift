// BEGIN BOSH CONNECTOR ACTIVITY
import ActivityKit
import Capacitor
import UIKit

@objc(BoshConnectorActivityPlugin)
final class BoshConnectorActivityPlugin: CAPPlugin, CAPBridgedPlugin {
    let identifier = "BoshConnectorActivityPlugin"
    let jsName = "BoshConnectorActivity"
    let pluginMethods: [CAPPluginMethod] = [
        CAPPluginMethod(name: "sync", returnType: CAPPluginReturnPromise),
        CAPPluginMethod(name: "takeStation", returnType: CAPPluginReturnPromise)
    ]
    private static var pendingStation: String?
    private static weak var instance: BoshConnectorActivityPlugin?
    private var tokenTask: Task<Void, Never>?
    private var tokenActivityID: String?

    override func load() {
        Self.instance = self
    }

    static func handle(_ contexts: Set<UIOpenURLContext>) {
        for context in contexts { handle(context.url) }
    }

    @discardableResult
    static func handle(_ url: URL) -> Bool {
        guard url.scheme == "kg.bosh.tesla.activity", url.host == "station",
              let station = URLComponents(url: url, resolvingAgainstBaseURL: false)?
                .queryItems?.first(where: { $0.name == "station" })?.value,
              !station.isEmpty, station.utf8.count <= 1024 else { return false }
        pendingStation = station
        instance?.notifyListeners("openStation", data: [:])
        return true
    }

    @objc func takeStation(_ call: CAPPluginCall) {
        DispatchQueue.main.async {
            let station = Self.pendingStation
            Self.pendingStation = nil
            if let station { call.resolve(["station": station]) } else { call.resolve() }
        }
    }

    @objc func sync(_ call: CAPPluginCall) {
        guard #available(iOS 16.2, *) else { call.resolve(); return }
        Task { @MainActor in
            let now = Date().timeIntervalSince1970
            let entries = (call.getArray("waits", JSObject.self) ?? []).prefix(10)
            let waits = entries.compactMap { row -> ConnectorActivityAttributes.Wait? in
                guard let id = row["id"] as? String, let name = row["station"] as? String,
                      let type = row["type"] as? String, let end = row["expiresAt"] as? NSNumber,
                      end.doubleValue > now else { return nil }
                return .init(id: id, station: String(name.prefix(30)), connector: String(type.prefix(12)),
                             expiresAt: end.doubleValue)
            }
            let ids = waits.map { $0.id }
            let requestID = ids.joined(separator: ",")
            let activities = Activity<ConnectorActivityAttributes>.activities
            let existing = activities.first { item in
                item.attributes.requestID == requestID && item.attributes.waits != nil &&
                item.attributes.stationID == call.getString("stationId") &&
                item.attributes.waits?.map({ $0.station }) == waits.map({ $0.station })
            }
            for activity in activities where activity.id != existing?.id {
                await activity.end(nil, dismissalPolicy: .immediate)
            }
            guard let first = waits.first, let stationID = call.getString("stationId"),
                  ActivityAuthorizationInfo().areActivitiesEnabled else {
                tokenTask?.cancel()
                tokenActivityID = nil
                call.resolve()
                return
            }

            do {
                let activity: Activity<ConnectorActivityAttributes>
                if let existing {
                    activity = existing
                } else {
                    let state = ConnectorActivityAttributes.ContentState(
                        startedAt: now, expiresAt: first.expiresAt, outcome: "waiting"
                    )
                    activity = try Activity.request(
                        attributes: ConnectorActivityAttributes(waits: waits, requestID: requestID, stationID: stationID,
                                                                station: first.station, connector: first.connector),
                        content: ActivityContent(state: state, staleDate: waits.last.map { Date(timeIntervalSince1970: $0.expiresAt) }),
                        pushType: .token
                    )
                }
                if tokenActivityID != activity.id {
                    tokenTask?.cancel()
                    tokenActivityID = activity.id
                    tokenTask = Task { [weak self] in
                        for await token in activity.pushTokenUpdates {
                            guard !Task.isCancelled else { return }
                            self?.emitToken(token, requestID: requestID)
                        }
                    }
                }
                if let token = activity.pushToken {
                    emitToken(token, requestID: requestID)
                }
                call.resolve()
            } catch {
                call.reject("Live Activity is unavailable", nil, error)
            }
        }
    }

    private func emitToken(_ data: Data, requestID: String) {
        let token = data.map { String(format: "%02x", $0) }.joined()
        let ids = requestID.split(separator: ",").map(String.init)
        guard let first = ids.first else { return }
        notifyListeners("pushToken", data: ["id": first, "ids": ids, "token": token], retainUntilConsumed: true)
    }
}
// END BOSH CONNECTOR ACTIVITY
