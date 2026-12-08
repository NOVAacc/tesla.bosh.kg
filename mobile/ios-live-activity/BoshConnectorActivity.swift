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
            let requestID = call.getString("id")
            let activities = Activity<ConnectorActivityAttributes>.activities
            for activity in activities where activity.attributes.requestID != requestID {
                await activity.end(nil, dismissalPolicy: .immediate)
            }
            guard let requestID, let stationID = call.getString("stationId"),
                  let station = call.getString("station"), let connector = call.getString("type"),
                  let deadline = call.getDouble("expiresAt"), deadline > Date().timeIntervalSince1970,
                  ActivityAuthorizationInfo().areActivitiesEnabled else {
                call.resolve()
                return
            }

            do {
                let activity: Activity<ConnectorActivityAttributes>
                if let existing = activities.first(where: { $0.attributes.requestID == requestID }) {
                    activity = existing
                } else {
                    let state = ConnectorActivityAttributes.ContentState(
                        startedAt: Date().timeIntervalSince1970, expiresAt: deadline, outcome: "waiting"
                    )
                    activity = try Activity.request(
                        attributes: ConnectorActivityAttributes(requestID: requestID, stationID: stationID,
                                                                station: station, connector: connector),
                        content: ActivityContent(state: state, staleDate: state.end),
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
        notifyListeners("pushToken", data: ["id": requestID, "token": token], retainUntilConsumed: true)
    }
}
// END BOSH CONNECTOR ACTIVITY
